<?php

use App\Domain\Care\CareException;
use App\Domain\Care\Cases;
use App\Domain\Care\Prayers;
use App\Domain\Members\Members;
use App\Models\CareCase;
use App\Models\PrayerRequest;
use Illuminate\Support\Facades\DB;

// Part 3: pastoral care cases (carers, visits and notes, need-to-know, reads in the audit trail) and prayer requests
// (shared only as widely as the person allowed, prayer chains, answered prayers).

/** Lamashegu with a pastor, a care officer, a carer (area head: care.view only) and a member, Ama. */
function careAtLamashegu(): array
{
    [$church, $owner, $district, $lamashegu, $bolga] = churchWithAssemblies();
    $ama = app(Members::class)->add($owner, $lamashegu, ['first_name' => 'Ama', 'last_name' => 'Mensah'], stage('member'));
    $pastor = staffWith($owner, 'pastor', $lamashegu, 'pastor@example.test');
    $officer = staffWith($owner, 'care_officer', $lamashegu, 'officer@example.test');
    $carer = staffWith($owner, 'area_head', $lamashegu, 'carer@example.test');
    $secretary = staffWith($owner, 'secretary', $lamashegu, 'secretary@example.test');
    $bolgaPastor = staffWith($owner, 'pastor', $bolga, 'bolga@example.test');

    return compact('church', 'owner', 'district', 'lamashegu', 'bolga', 'ama', 'pastor', 'officer', 'carer', 'secretary', 'bolgaPastor');
}

it('raises a case, gives it to carers, and keeps notes only for those who need to know', function () {
    ['lamashegu' => $lamashegu, 'ama' => $ama, 'pastor' => $pastor, 'officer' => $officer, 'carer' => $carer, 'secretary' => $secretary,
        'bolgaPastor' => $bolgaPastor] = careAtLamashegu();
    $cases = app(Cases::class);

    $case = $cases->raise($pastor, $lamashegu, $ama, null, null, 'bereavement', 'Lost her father on Monday.', false, true, [$carer], now()->addDay()->toDateString());
    expect($case->reference())->toBe('GCI-C00001')->and($case->personName())->toBe('Ama Mensah')
        ->and($carer->unreadNotifications()->first()->data['body'])->not->toContain('father');

    // The secretary has no pastoral care; Bolgatanga's pastor is elsewhere: for them the case is not there.
    expect(fn () => $cases->raise($secretary, $lamashegu, $ama, null, null, 'sickness', 'x', false, false))->toThrow(CareException::class);
    $this->actingAs($secretary)->getJson("/api/care-cases/{$case->id}")->assertNotFound();
    $this->actingAs($bolgaPastor)->getJson("/api/care-cases/{$case->id}")->assertNotFound();
    $this->actingAs($bolgaPastor)->getJson('/api/care-cases?scope=all')->assertOk()->assertJsonPath('total', 0);

    // The carer logs a visit and sets the next one; the officer (care.manage there) sees it too.
    $cases->note($carer, $case, 'visit', today()->toDateString(), 'Prayed with the family; funeral on the 20th.', now()->addDays(3)->toDateString());
    expect(fn () => $cases->note($carer, $case, 'call', now()->addDay()->toDateString(), 'Too early'))->toThrow(CareException::class, 'today or earlier');
    $this->actingAs($officer)->getJson("/api/care-cases/{$case->id}")->assertOk()->assertJsonPath('notes.0.body', 'Prayed with the family; funeral on the 20th.')
        ->assertJsonPath('carers.0', 'Carer')->assertJsonPath('can.manage', true);
    $this->actingAs($carer)->getJson('/api/care-cases')->assertOk()->assertJsonPath('rows.0.reference', 'GCI-C00001');

    // A carer cannot give the case out; they may take themselves off it.
    expect(fn () => $cases->give($carer, $case, $officer))->toThrow(CareException::class);
    expect(fn () => $cases->give($pastor, $case, $secretary))->toThrow(CareException::class, 'may not care for people');

    // What was said is encrypted in the database, and never in the audit trail or the outbox.
    $raw = DB::table('care_cases')->where('id', $case->id)->value('summary');
    expect($raw)->not->toContain('father')
        ->and(DB::table('care_notes')->value('body'))->not->toContain('funeral')
        ->and(DB::table('audit_events')->where('subject_id', $case->id)->pluck('changes')->implode(' '))->not->toContain('father')
        ->and(DB::table('outbox_events')->where('aggregate_id', $case->id)->pluck('payload')->implode(' '))->not->toContain('father')
        ->and(DB::table('outbox_events')->where('aggregate_type', 'care_note')->pluck('payload')->implode(' '))->not->toContain('funeral');

    // Every opening of the case is recorded.
    expect(DB::table('audit_events')->where('action', 'care_case.viewed')->where('subject_id', $case->id)->count())->toBe(1);

    $cases->close($carer, $case, 'Family settled after the funeral.');
    expect(fn () => $cases->note($carer, $case->fresh(), 'call', today()->toDateString(), 'x'))->toThrow(CareException::class, 'closed');
    $cases->reopen($pastor, $case->fresh(), 'Asked for more support');
    expect($case->fresh()->status)->toBe('open');
});

it('keeps a confidential case to its carers and whoever raised it', function () {
    ['lamashegu' => $lamashegu, 'ama' => $ama, 'pastor' => $pastor, 'officer' => $officer, 'carer' => $carer, 'owner' => $owner] = careAtLamashegu();
    $cases = app(Cases::class);

    $case = $cases->raise($pastor, $lamashegu, $ama, null, null, 'counselling', 'Marriage counselling.', true, false, [$officer]);
    // The owner holds every permission, yet a confidential case is need-to-know.
    expect($cases->maySee($owner, $case))->toBeFalse()->and($cases->maySee($carer, $case))->toBeFalse()
        ->and($cases->mayWork($officer, $case))->toBeTrue()->and($cases->mayWork($pastor, $case))->toBeTrue();
    $this->actingAs($owner)->getJson('/api/care-cases?scope=all')->assertOk()->assertJsonPath('total', 0);
    $this->actingAs($owner)->getJson("/api/care-cases/{$case->id}")->assertNotFound();

    // A carer who cannot give cases out keeps the confidential case they raise, so it is never left with nobody.
    $own = $cases->raise($carer, $lamashegu, null, 'Yaw Boateng', '0240000000', 'hardship', 'Lost his job.', true, false);
    expect($cases->isCarer($carer, $own))->toBeTrue()->and($cases->maySee($pastor, $own))->toBeFalse();
    expect(fn () => $cases->raise($carer, $lamashegu, null, 'X', null, 'other', 'y', false, false, [$officer]))->toThrow(CareException::class, 'choose the carers');

    // A pastor who is not a carer cannot make an open case confidential (they would lose sight of it).
    $open = $cases->raise($officer, $lamashegu, $ama, null, null, 'sickness', 'Malaria.', false, false, [$carer]);
    expect(fn () => $cases->update($pastor, $open, 'sickness', 'Malaria.', true, false, null))->toThrow(CareException::class, 'carers first');
});

it('shares prayer requests only as widely as allowed, with chains, marks and answers', function () {
    ['lamashegu' => $lamashegu, 'district' => $district, 'ama' => $ama, 'pastor' => $pastor, 'officer' => $officer, 'carer' => $carer,
        'secretary' => $secretary, 'bolgaPastor' => $bolgaPastor, 'owner' => $owner] = careAtLamashegu();
    $prayers = app(Prayers::class);
    $intercessor = staffWith($owner, 'deacon', $lamashegu, 'intercessor@example.test');

    expect(fn () => $prayers->addChain($pastor, $district, 'District intercessors'))->toThrow(CareException::class);
    $chain = $prayers->addChain($owner, $district, 'District intercessors');
    $prayers->setChainMembers($owner, $chain, [$intercessor]);
    expect(fn () => $prayers->addChain($owner, $district, 'district intercessors'))->toThrow(CareException::class, 'already has');

    $pastors = $prayers->record($secretary, $lamashegu, $ama, null, false, 'Healing for her mother.', 'pastors', null);
    $toChain = $prayers->record($secretary, $lamashegu, $ama, null, true, 'A new job.', 'chain', $chain);
    $church = $prayers->record($secretary, $lamashegu, null, 'Kofi', false, 'Safe travel.', 'church', null);
    expect($intercessor->unreadNotifications()->count())->toBe(1)
        ->and($intercessor->unreadNotifications()->first()->data['body'])->not->toContain('job');

    $seen = fn ($u) => collect($this->actingAs($u)->getJson('/api/prayer-requests')->assertOk()->json('rows'))->pluck('person', 'request')->all();
    // The intercessor (deacon: members.view) reads the chain's request without the name, and the church's.
    expect($seen($intercessor))->toEqual(['Safe travel.' => 'Kofi', 'A new job.' => 'Anonymous']);
    // The pastor there reads all, with names; Bolgatanga's pastor none.
    expect($seen($pastor))->toHaveKeys(['Healing for her mother.', 'A new job.', 'Safe travel.'])->and($seen($pastor)['A new job.'])->toBe('Ama Mensah');
    expect($seen($bolgaPastor))->toBe([]);
    expect(DB::table('audit_events')->where('action', 'prayer_requests.read')->count())->toBeGreaterThanOrEqual(2);

    $prayers->prayed($intercessor, $toChain);
    $prayers->prayed($intercessor, $toChain);
    expect($toChain->marks()->count())->toBe(1);
    expect(fn () => $prayers->prayed($intercessor, $pastors))->toThrow(CareException::class);
    expect(fn () => $prayers->answered($intercessor, $toChain, 'Got it'))->toThrow(CareException::class);
    $prayers->answered($secretary, $toChain, 'Started work on Monday.');
    expect($toChain->fresh()->status)->toBe('answered')->and(DB::table('prayer_requests')->where('id', $toChain->id)->value('testimony'))->not->toContain('Monday');

    // A request that needs more than prayer becomes a care case.
    $case = $prayers->toCase($officer, $pastors, 'sickness', false, [$carer]);
    expect($case->summary)->toBe('Healing for her mother.')->and($pastors->fresh()->care_case_id)->toBe($case->id);
});

it('erases what was said in care and prayer with the person', function () {
    ['lamashegu' => $lamashegu, 'ama' => $ama, 'pastor' => $pastor, 'secretary' => $secretary, 'owner' => $owner] = careAtLamashegu();
    $case = app(Cases::class)->raise($pastor, $lamashegu, $ama, null, null, 'sickness', 'In hospital with typhoid.', false, false, [$pastor]);
    app(Cases::class)->note($pastor, $case, 'hospital', today()->toDateString(), 'Visited at the ward.');
    $p = app(Prayers::class)->record($secretary, $lamashegu, $ama, null, false, 'Quick recovery.', 'pastors', null);

    app(Members::class)->erase($owner, $ama, 'Asked to be forgotten');

    expect(CareCase::query()->find($case->id)->summary)->toBe('[erased]')->and($case->notes()->first()->body)->toBe('[erased]')
        ->and(PrayerRequest::query()->find($p->id)->request)->toBe('[erased]');
});

it('shows care on the menu, the portal and a person\'s page only to those with the need to know', function () {
    ['lamashegu' => $lamashegu, 'ama' => $ama, 'pastor' => $pastor, 'carer' => $carer, 'secretary' => $secretary] = careAtLamashegu();
    app(Cases::class)->raise($pastor, $lamashegu, $ama, null, null, 'new_baby', 'Baby boy born.', false, true, [], today()->toDateString());

    $labels = fn ($u) => collect($this->actingAs($u)->getJson('/api/shell')->assertOk()->json('menu.tabs'))->pluck('label')->all();
    expect($labels($pastor))->toContain('Care')->and($labels($secretary))->toContain('Care'); // prayer requests only
    $portal = collect($this->actingAs($pastor)->getJson('/api/portal')->assertOk()->json('reminders'))->keyBy('label');
    expect($portal['Care cases nobody is caring for']['count'])->toBe(1)->and($portal['Care cases nobody is caring for']['urgent'])->toBeTrue();

    $this->actingAs($pastor)->getJson("/api/members/{$ama->id}")->assertOk()->assertJsonPath('care.0.kind', 'new_baby')->assertJsonPath('can.care', true);
    $this->actingAs($secretary)->getJson("/api/members/{$ama->id}")->assertOk()->assertJsonPath('care', null)->assertJsonPath('can.care', false);
    $this->actingAs($carer)->getJson("/api/members/{$ama->id}")->assertOk()->assertJsonPath('care', []);
});
