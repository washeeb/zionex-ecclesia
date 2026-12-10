<?php

use App\Domain\Events\EventException;
use App\Domain\Events\Events;
use App\Domain\Members\Members;
use App\Models\EventRegistration;
use Illuminate\Support\Facades\DB;

// Part 5a: events, tickets, registration with capacity and a waiting list, payment at the desk, check-in.

/** A published event at Lamashegu with 3 seats, a waiting list, and a free and a paid ticket (GHS 50.00). */
function eventAtLamashegu(): array
{
    [$church, $owner, $district, $lamashegu, $bolga] = churchWithAssemblies();
    $events = app(Events::class);
    $event = $events->plan($owner, $lamashegu, ['title' => 'Youth camp', 'venue' => 'Church hall', 'starts_at' => now()->addWeek()->setTime(9, 0)->toIso8601String(),
        'registration' => true, 'capacity' => 3, 'waitlist' => true]);
    $free = $event->tickets()->firstOrFail();
    $paid = $events->addTicket($owner, $event, 'With meals', 5000, null);
    $events->publish($owner, $event->fresh());
    $ama = app(Members::class)->add($owner, $lamashegu, ['first_name' => 'Ama', 'last_name' => 'Mensah', 'email' => 'ama@example.test'], stage('member'));

    return compact('church', 'owner', 'district', 'lamashegu', 'bolga', 'event', 'free', 'paid', 'ama');
}

it('fills the seats, keeps a waiting list, and moves it up when someone cancels', function () {
    ['owner' => $owner, 'event' => $event, 'free' => $free, 'paid' => $paid, 'ama' => $ama] = eventAtLamashegu();
    $events = app(Events::class);

    $a = $events->register($owner, $free, $ama, null, null, null, 1);
    $b = $events->register($owner, $paid, null, 'Kwame Visitor', '0240000001', null, 2);
    $c = $events->register($owner, $free, null, 'Esi Late', null, null, 1);
    expect([$a->status, $b->status, $c->status])->toBe(['confirmed', 'confirmed', 'waiting'])
        ->and($b->amount_minor)->toBe(10000)->and($a->email)->toBe('ama@example.test')
        ->and(strlen($a->code))->toBe(6)
        ->and(fn () => $events->register($owner, $free, $ama, null, null, null, 1))->toThrow(EventException::class, 'already registered');

    // Paid tickets come in only once paid; mobile money needs its reference; receipts follow on.
    expect(fn () => $events->checkIn($owner, $b->fresh()))->toThrow(EventException::class, 'not paid')
        ->and(fn () => $events->pay($owner, $b->fresh(), 'momo', ''))->toThrow(EventException::class, 'reference');
    $events->pay($owner, $b->fresh(), 'momo', 'MP123456');
    expect($b->fresh()->receipt_no)->toBe('GCI-ER000001')
        ->and(fn () => $events->pay($owner, $b->fresh(), 'cash', null))->toThrow(EventException::class, 'already paid');
    $events->checkIn($owner, $b->fresh());
    expect(fn () => $events->checkIn($owner, $b->fresh()))->toThrow(EventException::class, 'came in')
        ->and(fn () => $events->cancelRegistration($owner, $b->fresh(), 'Changed mind'))->toThrow(EventException::class, 'already come in');

    // Ama cancels: Esi moves up from the waiting list.
    $events->cancelRegistration($owner, $a->fresh(), 'Travelling');
    expect($c->fresh()->status)->toBe('confirmed')->and($event->fresh()->seatsTaken())->toBe(3);

    // Full, with the waiting list off: refused.
    $event->fresh()->forceFill(['waitlist' => false])->save();
    expect(fn () => $events->register($owner, $free, null, 'One more', null, null, 1))->toThrow(EventException::class, 'full');

    // The personal details of non-members stay out of the audit trail.
    $logged = DB::table('audit_events')->where('subject_id', $b->id)->pluck('changes')->implode(' ');
    expect($logged)->not->toContain('Kwame')->not->toContain('0240000001')->not->toContain($b->code);
});

it('cancels an event and keeps track of money to give back', function () {
    ['owner' => $owner, 'event' => $event, 'paid' => $paid] = eventAtLamashegu();
    $events = app(Events::class);
    $r = $events->register($owner, $paid, null, 'Kwame Visitor', null, null, 1);
    $events->pay($owner, $r->fresh(), 'cash', null);
    expect(fn () => $events->updateTicket($owner, $paid->fresh(), 'With meals', 6000, null, true))->toThrow(EventException::class, 'price cannot change')
        ->and(fn () => $events->refunded($owner, $r->fresh(), 'Given back'))->toThrow(EventException::class, 'Cancel the registration');

    $events->cancel($owner, $event->fresh(), 'Venue flooded');
    $this->actingAs($owner)->getJson("/api/events/{$event->id}")->assertOk()->assertJsonPath('figures.to_refund', 1)->assertJsonPath('status', 'cancelled');
    $events->refunded($owner, $r->fresh(), 'Given back in cash');
    expect($r->fresh()->refunded_at)->not->toBeNull()
        ->and(fn () => $events->register($owner, $paid, null, 'Late', null, null, 1))->toThrow(EventException::class, 'cancelled');
});

it('shows events to the places below and above, and registrations only to the desk', function () {
    ['owner' => $owner, 'event' => $event, 'free' => $free, 'district' => $district, 'lamashegu' => $lamashegu, 'bolga' => $bolga] = eventAtLamashegu();
    $events = app(Events::class);
    $r = $events->register($owner, $free, null, 'Kwame Visitor', null, null, 1);
    $convention = $events->plan($owner, $district, ['title' => 'District convention', 'starts_at' => now()->addMonth()->toIso8601String(), 'registration' => false]);
    $events->publish($owner, $convention);
    $events->plan($owner, $lamashegu, ['title' => 'Still a draft', 'starts_at' => now()->addDays(3)->toIso8601String(), 'registration' => false]);

    $elder = staffWith($owner, 'elder', $lamashegu, 'elder@example.test');
    $deacon = staffWith($owner, 'deacon', $lamashegu, 'deacon@example.test');
    $other = staffWith($owner, 'elder', $bolga, 'bolga@example.test');

    // An elder at Lamashegu sees its event and the district's, not the draft; no registrations.
    $this->actingAs($elder)->getJson('/api/events')->assertOk()->assertJsonCount(2, 'rows')->assertJsonPath('can_plan', false);
    $this->actingAs($elder)->getJson("/api/events/{$event->id}")->assertOk()->assertJsonPath('figures', null)->assertJsonPath('can.checkin', false);
    $this->actingAs($elder)->getJson("/api/events/{$event->id}/registrations")->assertForbidden();
    $this->actingAs($other)->getJson("/api/events/{$event->id}")->assertNotFound();

    // A deacon checks people in by their code, and takes registrations at the door; they cannot record payments.
    $this->actingAs($deacon)->getJson("/api/events/{$event->id}/code?code=".strtolower($r->code))->assertOk()->assertJsonPath('name', 'Kwame Visitor');
    $this->actingAs($deacon)->postJson("/api/event-registrations/{$r->id}/check-in")->assertOk();
    $this->actingAs($deacon)->postJson("/api/events/{$event->id}/registrations", ['ticket_id' => $free->id, 'name' => 'Walk-in', 'seats' => 1])->assertCreated();
    $paid = EventRegistration::query()->where('event_id', $event->id)->where('amount_minor', '>', 0)->first();
    expect($paid)->toBeNull();
    $this->actingAs($deacon)->postJson("/api/events/{$event->id}/publish")->assertStatus(422);
    $this->actingAs($deacon)->getJson("/api/events/{$event->id}/registrations?q=kwame")->assertOk()->assertJsonCount(1, 'rows');
});
