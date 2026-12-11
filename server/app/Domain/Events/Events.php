<?php

namespace App\Domain\Events;

use App\Domain\Giving\Receipts;
use App\Domain\Numbers;
use App\Models\Church;
use App\Models\ChurchUnit;
use App\Models\Event;
use App\Models\EventRegistration;
use App\Models\EventTicket;
use App\Models\Member;
use App\Models\MemberAccount;
use App\Models\User;
use App\Security\Authorizer;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Mail;
use Throwable;
use ZionEX\Platform\Audit\Actor;
use ZionEX\Platform\Audit\Recorder;

/**
 * Events and registration (part 5a).
 *  - events.manage at the event's place: plan, publish and cancel events, keep tickets, take registrations, record
 *    payments, cancel registrations.
 *  - events.checkin there: take registrations at the door and check people in (paid tickets must be paid first;
 *    the payment itself is recorded by someone with events.manage).
 *  - events.view: see events at their places, and those of the places above them (a district's convention shows to
 *    its assemblies). Who registered is for those who manage or check in.
 * Money is in minor units of the church's currency. A paid ticket is marked paid by hand (cash, or the mobile-money
 * reference) and gets the church's next receipt number; online payment comes with giving (part 7).
 */
final class Events
{
    /** No 0/O, 1/I/L, 2/Z, 5/S, 6/G, 8/B: easy to read off a phone and say aloud. */
    private const CODE_LETTERS = 'ACDEFHJKMNPRTUVWXY3479';

    public function __construct(private readonly Recorder $recorder, private readonly Authorizer $authz) {}

    /** @param array<string, mixed> $d title, description, venue, starts_at, ends_at, registration, capacity, waitlist, registration_closes_at */
    public function plan(User $by, ChurchUnit $at, array $d): Event
    {
        if ($at->church_id !== $by->church_id || ! $at->is_active) {
            throw new EventException('Choose an open place for the event.');
        }
        $this->mustManageAt($by, $at);

        return $this->recorder->transaction(function () use ($by, $at, $d) {
            $event = $this->recorder->save($by->actor(), new Event(['church_id' => $by->church_id, 'unit_id' => $at->id, 'created_by' => $by->id]
                + $this->details($d)), 'event.planned');
            // Every event with registration starts with one free ticket, renamed or priced as needed.
            if ($event->registration) {
                $this->addTicket($by, $event, 'General', 0, null);
            }

            return $event;
        });
    }

    public function update(User $by, Event $event, array $d): Event
    {
        $this->mustManage($by, $event);
        if ($event->status === 'cancelled') {
            throw new EventException('This event is cancelled.');
        }
        $details = $this->details($d);
        if (! $details['registration'] && $event->registrations()->where('status', '!=', 'cancelled')->exists()) {
            throw new EventException('People have registered. Cancel their registrations before turning registration off.');
        }
        if ($details['capacity'] !== null && $details['capacity'] < $event->seatsTaken()) {
            throw new EventException("{$event->seatsTaken()} seats are already taken; the capacity cannot be lower.");
        }
        $event->fill($details);

        return $this->recorder->transaction(function () use ($by, $event) {
            $this->recorder->save($by->actor(), $event, 'event.updated');
            if ($event->registration && ! $event->tickets()->exists()) {
                $this->addTicket($by, $event, 'General', 0, null);
            }
            $this->promote($by, $event);

            return $event;
        });
    }

    public function publish(User $by, Event $event): Event
    {
        $this->mustManage($by, $event);
        if ($event->status !== 'draft') {
            throw new EventException('Only a draft is published.');
        }
        $event->status = 'published';

        return $this->recorder->save($by->actor(), $event, 'event.published');
    }

    /** Cancelled with a reason; its registrations stay (and paid ones show as to refund). */
    public function cancel(User $by, Event $event, string $reason): Event
    {
        $this->mustManage($by, $event);
        if ($event->status === 'cancelled') {
            throw new EventException('This event is already cancelled.');
        }
        $event->fill(['status' => 'cancelled', 'cancel_reason' => $this->reason($reason)]);

        return $this->recorder->save($by->actor(), $event, 'event.cancelled', $event->cancel_reason);
    }

    public function addTicket(User $by, Event $event, string $name, int $priceMinor, ?int $capacity): EventTicket
    {
        $this->mustManage($by, $event);
        if (! $event->registration) {
            throw new EventException('Turn registration on for this event first.');
        }

        return $this->recorder->save($by->actor(), new EventTicket(['church_id' => $event->church_id, 'event_id' => $event->id,
            'currency' => Church::query()->whereKey($event->church_id)->value('currency')] + $this->ticket($event, $name, $priceMinor, $capacity)), 'event_ticket.added');
    }

    public function updateTicket(User $by, EventTicket $ticket, string $name, int $priceMinor, ?int $capacity, bool $active): EventTicket
    {
        $event = $ticket->event;
        $this->mustManage($by, $event);
        $details = $this->ticket($event, $name, $priceMinor, $capacity, $ticket);
        if ($details['price_minor'] !== $ticket->price_minor && $event->registrations()->where('ticket_id', $ticket->id)->where('status', '!=', 'cancelled')->exists()) {
            throw new EventException('People hold this ticket: its price cannot change. Add another ticket type instead.');
        }
        if ($capacity !== null && $capacity < $event->seatsTaken($ticket->id)) {
            throw new EventException('More seats are already taken on this ticket.');
        }
        $ticket->fill($details + ['is_active' => $active]);

        return $this->recorder->save($by->actor(), $ticket, 'event_ticket.updated');
    }

    /**
     * Register someone (a member, or a named person with a phone or e-mail). Confirmed while seats remain, on the
     * waiting list when full and the event keeps one, refused otherwise.
     */
    public function register(User $by, EventTicket $ticket, ?Member $member, ?string $name, ?string $phone, ?string $email, int $seats): EventRegistration
    {
        $event = Event::query()->with('unit')->findOrFail($ticket->event_id);
        if (! $this->mayTake($by, $event)) {
            throw new EventException('You may not take registrations for this event.');
        }

        return $this->book($by->actor(), $by->id, $event, $ticket, $member, $name, $phone, $email, $seats);
    }

    /**
     * A member registering themselves in the member app (part 11b): for events at their assembly or the places above
     * it, published with registration open. The same seats, waiting list and confirmation as at the desk.
     */
    public function registerMember(MemberAccount $account, EventTicket $ticket, int $seats): EventRegistration
    {
        $event = Event::query()->with('unit')->findOrFail($ticket->event_id);
        $member = $account->member;
        if ($event->church_id !== $member->church_id || ! in_array($event->unit_id, $this->placesFor($member), true)) {
            throw new EventException('This event is not open to you here.');
        }

        return $this->book($account->actor(), null, $event, $ticket, $member, null, null, null, $seats);
    }

    /** Events a member may see and join: published, not over, at their assembly or the places above it. */
    public function forMember(Member $member): Builder
    {
        return Event::query()->where('church_id', $member->church_id)->where('status', 'published')
            ->whereIn('unit_id', $this->placesFor($member))
            ->where(fn ($q) => $q->where('ends_at', '>=', now())->orWhere(fn ($q) => $q->whereNull('ends_at')->where('starts_at', '>=', now()->subHours(6))));
    }

    /** @return list<string> the member's assembly and every place above it */
    public function placesFor(Member $member): array
    {
        $ids = [];
        $unit = ChurchUnit::query()->find($member->unit_id);
        while ($unit && ! in_array($unit->id, $ids, true)) {
            $ids[] = $unit->id;
            $unit = $unit->parent_id ? ChurchUnit::query()->find($unit->parent_id) : null;
        }

        return $ids;
    }

    private function book(Actor $actor, ?string $byId, Event $event, EventTicket $ticket, ?Member $member, ?string $name, ?string $phone, ?string $email, int $seats): EventRegistration
    {
        if ($ticket->event_id !== $event->id) {
            throw new EventException('Choose a ticket for this event.');
        }
        if (! $event->registration || $event->status !== 'published') {
            throw new EventException($event->status === 'cancelled' ? 'This event is cancelled.' : 'Registration is not open for this event.');
        }
        if (! $ticket->is_active) {
            throw new EventException('This ticket is no longer offered.');
        }
        if ($event->registration_closes_at && now()->gt($event->registration_closes_at)) {
            throw new EventException('Registration for this event has closed.');
        }
        if ($seats < 1 || $seats > 20) {
            throw new EventException('Register from 1 to 20 seats at a time.');
        }
        if ($member && ($member->church_id !== $event->church_id || $member->status !== 'active')) {
            throw new EventException('Choose an active member of this church.');
        }
        $name = $member ? null : trim((string) $name);
        if (! $member && ($name === '' || mb_strlen($name) > 150)) {
            throw new EventException('Choose the member, or give the person\'s name.');
        }
        $email = trim((string) $email) ?: ($member?->email);
        if ($email && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new EventException('That e-mail address does not look right.');
        }
        if ($member && $event->registrations()->where('member_id', $member->id)->where('status', '!=', 'cancelled')->exists()) {
            throw new EventException("{$member->name()} is already registered.");
        }

        $r = $this->recorder->transaction(function () use ($actor, $byId, $event, $ticket, $member, $name, $phone, $email, $seats) {
            // Under the lock, as it is now: two people at two desks cannot take the last seat.
            $event = Event::query()->lockForUpdate()->findOrFail($event->id);
            if ($event->status !== 'published') {
                throw new EventException('Registration is not open for this event.');
            }
            $status = $this->fits($event, $ticket, $seats) ? 'confirmed' : ($event->waitlist ? 'waiting' : null);
            if ($status === null) {
                throw new EventException('The event is full.');
            }
            $r = new EventRegistration(['church_id' => $event->church_id, 'event_id' => $event->id, 'ticket_id' => $ticket->id, 'member_id' => $member?->id,
                'name' => $name, 'phone' => trim((string) $phone) ?: ($member?->phone), 'email' => $email ?: null, 'seats' => $seats, 'status' => $status,
                'amount_minor' => $ticket->price_minor * $seats, 'currency' => $ticket->currency, 'registered_by' => $byId]);
            $r->number = (int) EventRegistration::query()->where('event_id', $event->id)->max('number') + 1;
            $r->code = $this->code($event);

            return $this->recorder->save($actor, $r, $status === 'waiting' ? 'event_registration.waiting' : 'event_registration.confirmed');
        });
        $this->tell($r, $r->status === 'waiting' ? 'You are on the waiting list' : 'You are registered');

        return $r;
    }

    /** A paid ticket paid at the desk: the full amount, cash or a mobile-money reference, with the next receipt number. */
    public function pay(User $by, EventRegistration $r, string $paidBy, ?string $reference): EventRegistration
    {
        $this->mustManage($by, $r->event);
        if ($r->status !== 'confirmed') {
            throw new EventException($r->status === 'waiting' ? 'They are still on the waiting list.' : 'This registration is cancelled.');
        }
        if (! $r->needsPayment()) {
            throw new EventException($r->amount_minor === 0 ? 'This ticket is free.' : 'This ticket is already paid.');
        }
        if (! isset(EventRegistration::PAID_BY[$paidBy])) {
            throw new EventException('Say how it was paid.');
        }
        $reference = trim((string) $reference);
        if ($paidBy === 'momo' && $reference === '') {
            throw new EventException('Give the mobile-money transaction reference.');
        }

        return $this->recorder->transaction(fn () => $this->markPaid($by->actor(), $r, $paidBy, $reference, $by->id));
    }

    /**
     * A ticket paid online and confirmed by the provider (part 7c): marked paid by Zoe itself, inside the caller's
     * transaction, with the next receipt number. Never called for a payment twice.
     */
    public function payOnline(EventRegistration $r, string $reference): EventRegistration
    {
        if (! $r->needsPayment()) {
            return $r; // paid at the desk meanwhile: the online payment shows as paid too, for the church to refund one
        }

        return $this->markPaid(Actor::system($r->church_id, 'Online payments', 'web'), $r, 'online', $reference, null);
    }

    private function markPaid(Actor $actor, EventRegistration $r, string $paidBy, string $reference, ?string $byId): EventRegistration
    {
        // Receipt numbers follow one after another for the whole church, from its counter (COP-ER000001).
        $r->forceFill(['receipt_no' => Numbers::next($r->church_id, 'ticket_receipt', 'ER')]);
        $r->fill(['paid_by' => $paidBy, 'payment_ref' => mb_substr($reference, 0, 100) ?: null, 'paid_at' => now(), 'paid_recorded_by' => $byId]);

        $r = $this->recorder->save($actor, $r, 'event_registration.paid');
        app(Receipts::class)->afterTicket($r); // by SMS or e-mail, when the church sends receipts by itself (part 7d)

        return $r;
    }

    /** Cancelled, with a reason. A paid one says whether the money was given back. The first on the waiting list who fits moves up. */
    public function cancelRegistration(User $by, EventRegistration $r, string $reason, bool $refunded = false): EventRegistration
    {
        $this->mustManage($by, $r->event);
        if ($r->status === 'cancelled') {
            throw new EventException('This registration is already cancelled.');
        }
        if ($r->checked_in_at) {
            throw new EventException('They have already come in.');
        }

        return $this->recorder->transaction(function () use ($by, $r, $reason, $refunded) {
            Event::query()->whereKey($r->event_id)->lockForUpdate()->first();
            $r->fill(['status' => 'cancelled', 'cancelled_at' => now(), 'refunded_at' => $r->paid_at && $refunded ? now() : null]);
            $this->recorder->save($by->actor(), $r, 'event_registration.cancelled', $this->reason($reason));
            $this->promote($by, $r->event);

            return $r;
        });
    }

    /** The money of a cancelled registration (or of any paid one when the event is cancelled) was given back. */
    public function refunded(User $by, EventRegistration $r, string $note): EventRegistration
    {
        $this->mustManage($by, $r->event);
        if ($r->paid_at === null || $r->refunded_at !== null) {
            throw new EventException($r->paid_at === null ? 'Nothing was paid.' : 'This was already given back.');
        }
        if ($r->status !== 'cancelled' && $r->event->status !== 'cancelled') {
            throw new EventException('Cancel the registration first.');
        }
        $r->refunded_at = now();

        return $this->recorder->save($by->actor(), $r, 'event_registration.refunded', $this->reason($note));
    }

    /** At the door, by the registration's code (or the desk's search). Paid tickets must be paid. */
    public function checkIn(User $by, EventRegistration $r): EventRegistration
    {
        $event = $r->event;
        if (! $this->mayCheckIn($by, $event)) {
            throw new EventException('You may not check people in at this event.');
        }
        if ($event->status !== 'published') {
            throw new EventException($event->status === 'cancelled' ? 'This event is cancelled.' : 'This event is not published.');
        }
        if ($r->status !== 'confirmed') {
            throw new EventException($r->status === 'waiting' ? 'They are on the waiting list, not confirmed.' : 'This registration is cancelled.');
        }
        if ($r->checked_in_at) {
            throw new EventException("{$r->personName()} came in at {$r->checked_in_at->format('H:i')}.");
        }
        if ($r->needsPayment()) {
            throw new EventException('This ticket is not paid yet. Take the payment first.');
        }
        $r->fill(['checked_in_at' => now(), 'checked_in_by' => $by->id]);

        return $this->recorder->save($by->actor(), $r, 'event_registration.checked_in');
    }

    public function byCode(Event $event, string $code): ?EventRegistration
    {
        $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code));

        return $code === '' ? null : $event->registrations()->where('code', $code)->first();
    }

    /** Events the person may see: at their places and below, and at the places above them. */
    public function visible(User $me): Builder
    {
        $reach = array_values(array_unique([...$this->authz->reach($me, 'events.view', true), ...$this->authz->reach($me, 'events.manage', true),
            ...$this->authz->reach($me, 'events.checkin', true)]));
        $above = [];
        foreach (ChurchUnit::query()->whereIn('id', $reach)->get() as $u) {
            array_push($above, ...$this->authz->lineage($u));
        }

        return Event::query()->where('church_id', $me->church_id)->whereIn('unit_id', array_values(array_unique([...$reach, ...$above])));
    }

    public function mayManage(User $me, Event $event): bool
    {
        return $event->church_id === $me->church_id && $this->authz->allows($me, 'events.manage', $event->unit);
    }

    public function mayCheckIn(User $me, Event $event): bool
    {
        return $event->church_id === $me->church_id && ($this->authz->allows($me, 'events.checkin', $event->unit) || $this->mayManage($me, $event));
    }

    /** Take registrations: those who manage the event, and those at the door. */
    public function mayTake(User $me, Event $event): bool
    {
        return $this->mayCheckIn($me, $event);
    }

    private function fits(Event $event, EventTicket $ticket, int $seats): bool
    {
        return ($event->capacity === null || $event->seatsTaken() + $seats <= $event->capacity)
            && ($ticket->capacity === null || $event->seatsTaken($ticket->id) + $seats <= $ticket->capacity);
    }

    /** Move the waiting list up, in the order people registered, while seats allow. */
    private function promote(User $by, Event $event): void
    {
        foreach ($event->registrations()->where('status', 'waiting')->with('ticket')->orderBy('number')->get() as $w) {
            if ($this->fits($event, $w->ticket, $w->seats)) {
                $w->status = 'confirmed';
                $this->recorder->save($by->actor(), $w, 'event_registration.confirmed', 'A place came free');
                $this->tell($w, 'A place came free: you are registered');
            }
        }
    }

    /** The confirmation by e-mail when there is an address: the event, the code to show at the door, what is due. */
    private function tell(EventRegistration $r, string $what): void
    {
        if (! $r->email) {
            return;
        }
        $e = $r->event;
        $due = $r->needsPayment() ? sprintf("\nTo pay: %s %s.", $r->currency, number_format($r->amount_minor / 100, 2)) : '';
        try {
            Mail::raw("{$what} for {$e->title}, {$e->starts_at->format('l j F Y, H:i')}".($e->venue ? " at {$e->venue}" : '').".\n"
                ."Seats: {$r->seats}. Show this code at the door: {$r->code}.{$due}", fn ($m) => $m->to($r->email)->subject("{$e->title}: {$what}"));
        } catch (Throwable $err) {
            report($err); // The registration stands; the desk shows the code.
        }
    }

    private function code(Event $event): string
    {
        do {
            $code = '';
            for ($i = 0; $i < 6; $i++) {
                $code .= self::CODE_LETTERS[random_int(0, strlen(self::CODE_LETTERS) - 1)];
            }
        } while ($event->registrations()->where('code', $code)->exists());

        return $code;
    }

    /** @return array<string, mixed> */
    private function details(array $d): array
    {
        $title = trim((string) ($d['title'] ?? ''));
        if ($title === '' || mb_strlen($title) > 150) {
            throw new EventException('Give the event a title of up to 150 characters.');
        }
        try {
            $starts = CarbonImmutable::parse((string) ($d['starts_at'] ?? ''));
            $ends = ($d['ends_at'] ?? null) ? CarbonImmutable::parse($d['ends_at']) : null;
            $closes = ($d['registration_closes_at'] ?? null) ? CarbonImmutable::parse($d['registration_closes_at']) : null;
        } catch (Throwable) {
            throw new EventException('Give the day and time it starts.');
        }
        if ($ends && $ends->lt($starts)) {
            throw new EventException('It cannot end before it starts.');
        }
        $capacity = isset($d['capacity']) && $d['capacity'] !== '' && $d['capacity'] !== null ? (int) $d['capacity'] : null;
        if ($capacity !== null && ($capacity < 1 || $capacity > 100000)) {
            throw new EventException('Give a capacity from 1 seat, or leave it empty for no limit.');
        }
        $description = trim((string) ($d['description'] ?? ''));
        if (mb_strlen($description) > 3000) {
            throw new EventException('Keep the description under 3,000 characters.');
        }

        return ['title' => $title, 'description' => $description ?: null, 'venue' => mb_substr(trim((string) ($d['venue'] ?? '')), 0, 200) ?: null,
            'starts_at' => $starts, 'ends_at' => $ends, 'registration' => (bool) ($d['registration'] ?? false), 'capacity' => $capacity,
            'waitlist' => (bool) ($d['waitlist'] ?? false) && $capacity !== null, 'registration_closes_at' => $closes];
    }

    /** @return array<string, mixed> */
    private function ticket(Event $event, string $name, int $priceMinor, ?int $capacity, ?EventTicket $self = null): array
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100) {
            throw new EventException('Give the ticket a name (General, Adult, Child, VIP…).');
        }
        if ($event->tickets()->whereRaw('lower(name) = ?', [mb_strtolower($name)])->when($self, fn ($q) => $q->whereKeyNot($self->id))->exists()) {
            throw new EventException("This event already has a {$name} ticket.");
        }
        if ($priceMinor < 0 || $priceMinor > 100_000_000) {
            throw new EventException('Give a price of 0 (free) or more.');
        }
        if ($capacity !== null && $capacity < 1) {
            throw new EventException('Give the ticket\'s seats from 1, or leave it empty.');
        }

        return ['name' => $name, 'price_minor' => $priceMinor, 'capacity' => $capacity];
    }

    private function reason(string $reason): string
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new EventException('Give a reason. It is kept in the audit trail.');
        }

        return mb_substr($reason, 0, 255);
    }

    private function mustManage(User $by, Event $event): void
    {
        if (! $this->mayManage($by, $event)) {
            throw new EventException('You may not change this event.');
        }
    }

    private function mustManageAt(User $by, ChurchUnit $at): void
    {
        if (! $this->authz->allows($by, 'events.manage', $at)) {
            throw new EventException('You may not plan events here.');
        }
    }
}
