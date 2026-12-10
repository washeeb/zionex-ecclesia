<?php

namespace App\Http\Controllers\Api;

use App\Domain\Events\Events;
use App\Domain\Payments\OnlinePayments;
use App\Domain\Payments\PaymentException;
use App\Models\Church;
use App\Models\ChurchUnit;
use App\Models\Event;
use App\Models\EventRegistration;
use App\Models\EventTicket;
use App\Models\Member;
use App\Security\Authorizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

/** Events and registration (part 5a): the calendar, an event's tickets and registrations, payment at the desk, check-in. */
final class EventController
{
    use Concerns;

    public function index(Request $request, Events $events): JsonResponse
    {
        $me = $this->me($request);
        $f = $request->validate(['when' => 'nullable|in:upcoming,past,all', 'status' => 'nullable|in:draft,published,cancelled', 'q' => 'nullable|string|max:100',
            'unit_id' => 'nullable|uuid', 'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:200', 'all' => 'nullable|boolean']);
        $when = $f['when'] ?? 'upcoming';
        $query = $events->visible($me)
            ->when($when === 'upcoming', fn ($q) => $q->where(fn ($w) => $w->where('starts_at', '>=', today())->orWhere('ends_at', '>=', now())))
            ->when($when === 'past', fn ($q) => $q->where('starts_at', '<', today())->where(fn ($w) => $w->whereNull('ends_at')->orWhere('ends_at', '<', now())))
            ->when($f['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($f['q'] ?? null, fn ($q, $v) => $q->where(fn ($w) => $w->whereRaw('title ilike ?', ['%'.addcslashes($v, '%_\\').'%'])
                ->orWhereRaw('venue ilike ?', ['%'.addcslashes($v, '%_\\').'%'])))
            ->when($f['unit_id'] ?? null, fn ($q, $v) => $q->whereIn('unit_id', MemberController::placesUnder($this->unit($request, $v))));
        // A draft shows only to those who may change it.
        $manage = app(Authorizer::class)->reach($me, 'events.manage');
        $query->where(fn ($w) => $w->where('status', '!=', 'draft')->orWhereIn('unit_id', $manage));
        $total = (clone $query)->count();
        $per = ($f['all'] ?? false) ? 5000 : ($f['per_page'] ?? 50);
        $page = ($f['all'] ?? false) ? 1 : ($f['page'] ?? 1);
        $rows = $query->with('unit')->withSum(['registrations as taken' => fn ($r) => $r->where('status', 'confirmed')], 'seats')
            ->withCount(['registrations as waiting' => fn ($r) => $r->where('status', 'waiting')])
            ->orderBy('starts_at', $when === 'past' ? 'desc' : 'asc')->offset(($page - 1) * $per)->limit($per)->get();

        return response()->json(['rows' => $rows->map(fn (Event $e) => self::row($e) + ['taken' => (int) $e->taken, 'waiting' => (int) $e->waiting,
            'can_manage' => in_array($e->unit_id, $manage, true)]), 'total' => $total, 'page' => $page, 'per_page' => $per,
            'can_plan' => $manage !== [], 'currency' => $this->currency($request)]);
    }

    /** The places where the person may plan events. */
    public function options(Request $request): JsonResponse
    {
        $me = $this->me($request);
        $ids = app(Authorizer::class)->reach($me, 'events.manage');

        return response()->json(['places' => ChurchUnit::query()->where('church_id', $me->church_id)->where('is_active', true)->whereIn('id', $ids)
            ->orderByRaw("case level when 'head_office' then 0 when 'area' then 1 when 'district' then 2 else 3 end")->orderBy('name')->get()
            ->map(fn (ChurchUnit $u) => ['id' => $u->id, 'name' => $u->name]), 'currency' => $this->currency($request), 'paid_by' => EventRegistration::PAID_BY]);
    }

    public function show(Request $request, Events $events, string $id): JsonResponse
    {
        $me = $this->me($request);
        $event = $this->event($request, $events, $id);
        $door = $events->mayCheckIn($me, $event);
        $live = $event->registrations()->where('status', '!=', 'cancelled');
        $tickets = $event->tickets()->orderBy('price_minor')->orderBy('name')->get();
        $figures = $door ? [
            'confirmed' => (int) (clone $live)->where('status', 'confirmed')->sum('seats'),
            'waiting' => (int) (clone $live)->where('status', 'waiting')->sum('seats'),
            'checked_in' => (int) (clone $live)->whereNotNull('checked_in_at')->sum('seats'),
            'paid_minor' => (int) $event->registrations()->whereNotNull('paid_at')->whereNull('refunded_at')->sum('amount_minor'),
            'unpaid' => (clone $live)->where('status', 'confirmed')->where('amount_minor', '>', 0)->whereNull('paid_at')->count(),
            // Paid and not given back, on a cancelled registration or a cancelled event.
            'to_refund' => $event->registrations()->whereNotNull('paid_at')->whereNull('refunded_at')
                ->when($event->status !== 'cancelled', fn ($q) => $q->where('status', 'cancelled'))->count(),
        ] : null;

        return response()->json(self::row($event) + [
            'description' => $event->description, 'registration_closes_at' => $event->registration_closes_at?->toIso8601String(),
            'cancel_reason' => $event->cancel_reason,
            'tickets' => $tickets->map(fn (EventTicket $t) => ['id' => $t->id, 'name' => $t->name, 'price_minor' => $t->price_minor, 'currency' => $t->currency,
                'capacity' => $t->capacity, 'is_active' => $t->is_active, 'taken' => $door ? $event->seatsTaken($t->id) : null]),
            'figures' => $figures, 'paid_by' => EventRegistration::PAID_BY, 'paid_labels' => EventRegistration::PAID_LABELS,
            'can' => ['manage' => $events->mayManage($me, $event), 'checkin' => $door, 'register' => $door && $event->registration && $event->status === 'published'],
        ]);
    }

    public function registrations(Request $request, Events $events, string $id): JsonResponse
    {
        $me = $this->me($request);
        $event = $this->event($request, $events, $id);
        abort_unless($events->mayCheckIn($me, $event), 403, 'You may not do that here.');
        $f = $request->validate(['q' => 'nullable|string|max:100', 'status' => 'nullable|in:confirmed,waiting,cancelled,unpaid,in,refund,all',
            'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:500', 'all' => 'nullable|boolean']);
        $status = $f['status'] ?? 'all';
        $query = $event->registrations()
            ->when(in_array($status, ['confirmed', 'waiting', 'cancelled'], true), fn ($q) => $q->where('status', $status))
            ->when($status === 'all', fn ($q) => $q->where('status', '!=', 'cancelled'))
            ->when($status === 'unpaid', fn ($q) => $q->where('status', 'confirmed')->where('amount_minor', '>', 0)->whereNull('paid_at'))
            ->when($status === 'in', fn ($q) => $q->whereNotNull('checked_in_at'))
            ->when($status === 'refund', fn ($q) => $q->whereNotNull('paid_at')->whereNull('refunded_at')
                ->when($event->status !== 'cancelled', fn ($c) => $c->where('status', 'cancelled')))
            ->when($f['q'] ?? null, function ($q, $v) {
                $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $v));
                $like = '%'.addcslashes($v, '%_\\').'%';
                $q->where(fn ($w) => $w->whereRaw('event_registrations.name ilike ?', [$like])->orWhere('phone', 'like', $like)
                    ->orWhere('code', $code)->orWhere('receipt_no', strtoupper($v))
                    ->orWhereHas('member', fn ($m) => MemberController::searchWords($m, $v)));
            });
        $total = (clone $query)->count();
        $per = ($f['all'] ?? false) ? 5000 : ($f['per_page'] ?? 50);
        $page = ($f['all'] ?? false) ? 1 : ($f['page'] ?? 1);
        $rows = $query->with('member', 'ticket')->orderBy('number')->offset(($page - 1) * $per)->limit($per)->get();

        return response()->json(['rows' => $rows->map(fn (EventRegistration $r) => self::registration($r)), 'total' => $total, 'page' => $page, 'per_page' => $per]);
    }

    /** At the door: the registration with this code, if any. */
    public function byCode(Request $request, Events $events, string $id): JsonResponse
    {
        $event = $this->event($request, $events, $id);
        abort_unless($events->mayCheckIn($this->me($request), $event), 403, 'You may not do that here.');
        $r = $events->byCode($event, (string) $request->validate(['code' => 'required|string|max:20'])['code']);
        abort_if($r === null, 404, 'No registration has that code.');

        return response()->json(self::registration($r->load('member', 'ticket')));
    }

    public function store(Request $request, Events $events): JsonResponse
    {
        $d = $this->details($request, true);
        $event = $events->plan($this->me($request), $this->unit($request, $d['unit_id']), $d);

        return response()->json(['id' => $event->id], 201);
    }

    public function update(Request $request, Events $events, string $id): JsonResponse
    {
        $events->update($this->me($request), $this->event($request, $events, $id), $this->details($request, false));

        return response()->json(['ok' => true]);
    }

    public function publish(Request $request, Events $events, string $id): JsonResponse
    {
        $events->publish($this->me($request), $this->event($request, $events, $id));

        return response()->json(['ok' => true]);
    }

    public function cancel(Request $request, Events $events, string $id): JsonResponse
    {
        $events->cancel($this->me($request), $this->event($request, $events, $id), (string) $request->validate(['reason' => 'required|string|max:255'])['reason']);

        return response()->json(['ok' => true]);
    }

    public function storeTicket(Request $request, Events $events, string $id): JsonResponse
    {
        $d = $this->ticketData($request);
        $t = $events->addTicket($this->me($request), $this->event($request, $events, $id), $d['name'], $d['price_minor'], $d['capacity'] ?? null);

        return response()->json(['id' => $t->id], 201);
    }

    public function updateTicket(Request $request, Events $events, string $id): JsonResponse
    {
        $ticket = EventTicket::query()->where('church_id', $this->me($request)->church_id)->findOrFail($id);
        $this->event($request, $events, $ticket->event_id);
        $d = $this->ticketData($request) + $request->validate(['is_active' => 'required|boolean']);
        $events->updateTicket($this->me($request), $ticket, $d['name'], $d['price_minor'], $d['capacity'] ?? null, (bool) $d['is_active']);

        return response()->json(['ok' => true]);
    }

    public function register(Request $request, Events $events, string $id): JsonResponse
    {
        $me = $this->me($request);
        $event = $this->event($request, $events, $id);
        $d = $request->validate(['ticket_id' => 'required|uuid', 'member_id' => 'nullable|uuid', 'name' => 'nullable|string|max:150',
            'phone' => 'nullable|string|max:30', 'email' => 'nullable|string|max:150', 'seats' => 'required|integer|min:1|max:20']);
        $ticket = $event->tickets()->findOrFail($d['ticket_id']);
        $member = ($d['member_id'] ?? null) ? Member::query()->where('church_id', $me->church_id)->findOrFail($d['member_id']) : null;
        $r = $events->register($me, $ticket, $member, $d['name'] ?? null, $d['phone'] ?? null, $d['email'] ?? null, (int) $d['seats']);

        return response()->json(self::registration($r->load('member', 'ticket')), 201);
    }

    public function pay(Request $request, Events $events, string $id): JsonResponse
    {
        $r = $this->registrationOf($request, $events, $id);
        $d = $request->validate(['paid_by' => 'required|string', 'reference' => 'nullable|string|max:100']);

        return response()->json(self::registration($events->pay($this->me($request), $r, $d['paid_by'], $d['reference'] ?? null)->load('member', 'ticket')));
    }

    /** A link the person can pay the ticket with online (part 7c): signed, good for 14 days. */
    public function payLink(Request $request, Events $events, OnlinePayments $payments, string $id): JsonResponse
    {
        $r = $this->registrationOf($request, $events, $id);
        abort_unless($events->mayManage($this->me($request), $r->event), 403, 'You may not manage this event.');
        try {
            $payments->openFor('event');
        } catch (PaymentException $e) {
            abort(422, $e->getMessage());
        }
        abort_unless($r->status === 'confirmed' && $r->needsPayment(), 422, 'This ticket has nothing to pay.');

        return response()->json(['url' => URL::temporarySignedRoute('pay.event', now()->addDays(14), ['registration' => $r->id])]);
    }

    public function cancelRegistration(Request $request, Events $events, string $id): JsonResponse
    {
        $r = $this->registrationOf($request, $events, $id);
        $d = $request->validate(['reason' => 'required|string|max:255', 'refunded' => 'nullable|boolean']);
        $events->cancelRegistration($this->me($request), $r, $d['reason'], (bool) ($d['refunded'] ?? false));

        return response()->json(['ok' => true]);
    }

    public function refunded(Request $request, Events $events, string $id): JsonResponse
    {
        $r = $this->registrationOf($request, $events, $id);
        $events->refunded($this->me($request), $r, (string) $request->validate(['note' => 'required|string|max:255'])['note']);

        return response()->json(['ok' => true]);
    }

    public function checkIn(Request $request, Events $events, string $id): JsonResponse
    {
        $r = $this->registrationOf($request, $events, $id);

        return response()->json(self::registration($events->checkIn($this->me($request), $r)->load('member', 'ticket')));
    }

    /** @return array<string, mixed> */
    public static function row(Event $e): array
    {
        return ['id' => $e->id, 'title' => $e->title, 'unit' => $e->unit->only('id', 'name'), 'venue' => $e->venue,
            'starts_at' => $e->starts_at->toIso8601String(), 'ends_at' => $e->ends_at?->toIso8601String(), 'status' => $e->status,
            'registration' => $e->registration, 'capacity' => $e->capacity, 'waitlist' => $e->waitlist];
    }

    /** @return array<string, mixed> */
    public static function registration(EventRegistration $r): array
    {
        return ['id' => $r->id, 'reference' => $r->reference(), 'code' => $r->code, 'name' => $r->personName(), 'member_id' => $r->member_id,
            'phone' => $r->phone, 'email' => $r->email, 'ticket' => $r->ticket->only('id', 'name'), 'seats' => $r->seats, 'status' => $r->status,
            'amount_minor' => $r->amount_minor, 'currency' => $r->currency, 'paid_at' => $r->paid_at?->toIso8601String(), 'paid_by' => $r->paid_by,
            'payment_ref' => $r->payment_ref, 'receipt_no' => $r->receipt_no, 'refunded_at' => $r->refunded_at?->toIso8601String(),
            'checked_in_at' => $r->checked_in_at?->toIso8601String(), 'registered_at' => $r->created_at->toIso8601String()];
    }

    private function event(Request $request, Events $events, string $id): Event
    {
        $me = $this->me($request);
        $event = $events->visible($me)->with('unit')->findOrFail($id);
        abort_if($event->status === 'draft' && ! $events->mayManage($me, $event), 404);

        return $event;
    }

    private function registrationOf(Request $request, Events $events, string $id): EventRegistration
    {
        $r = EventRegistration::query()->where('church_id', $this->me($request)->church_id)->findOrFail($id);
        $r->setRelation('event', $this->event($request, $events, $r->event_id));

        return $r;
    }

    /** @return array<string, mixed> */
    private function details(Request $request, bool $new): array
    {
        return $request->validate(($new ? ['unit_id' => 'required|uuid'] : []) + ['title' => 'required|string|max:150', 'description' => 'nullable|string|max:3000',
            'venue' => 'nullable|string|max:200', 'starts_at' => 'required|date', 'ends_at' => 'nullable|date', 'registration' => 'required|boolean',
            'capacity' => 'nullable|integer|min:1|max:100000', 'waitlist' => 'nullable|boolean', 'registration_closes_at' => 'nullable|date']);
    }

    /** @return array{name: string, price_minor: int, capacity?: int|null} */
    private function ticketData(Request $request): array
    {
        return $request->validate(['name' => 'required|string|max:100', 'price_minor' => 'required|integer|min:0|max:100000000',
            'capacity' => 'nullable|integer|min:1|max:100000']);
    }

    private function currency(Request $request): string
    {
        return (string) Church::query()->whereKey($this->me($request)->church_id)->value('currency');
    }
}
