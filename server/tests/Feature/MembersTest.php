<?php

use App\Domain\Church\ChurchStructure;
use App\Domain\Members\FollowUps;
use App\Domain\Members\JourneyStages;
use App\Domain\Members\MemberException;
use App\Domain\Members\Members;
use App\Domain\Staff\StaffService;
use App\Models\JourneyStage;
use App\Models\Member;
use App\Models\User;
use App\Security\RoleCatalog;
use Illuminate\Support\Facades\DB;

// Part 2a: members and visitors, households, the journey, consent and follow-ups. Members belong to an assembly and
// are seen only from it or above; personal details never reach the audit trail and are erased on request (Act 843).

/** Head office > Tamale district > Lamashegu assembly; Bolgatanga assembly beside it under head office. */
function churchWithAssemblies(): array
{
    [$church, $owner] = withOwner();
    $s = app(ChurchStructure::class);
    $district = $s->add($owner->actor(), $church->headOffice(), 'district', 'Tamale District');
    $lamashegu = $s->add($owner->actor(), $district, 'assembly', 'Lamashegu Assembly');
    $bolga = $s->add($owner->actor(), $church->headOffice(), 'assembly', 'Bolgatanga Assembly');

    return [$church, $owner, $district, $lamashegu, $bolga];
}

function stage(string $key): JourneyStage
{
    return JourneyStage::query()->where('key', $key)->firstOrFail();
}

function staffWith(User $owner, string $role, $at, string $email): User
{
    return app(StaffService::class)->add($owner, ucfirst(strtok($email, '@')), $email, 'Staff-password-1', $role, $at);
}

it('starts every church with the six journey stages, which it may rename, add to, order and close', function () {
    [$church, $owner] = churchWithAssemblies();
    $stages = app(JourneyStages::class);

    expect(JourneyStage::query()->orderBy('position')->pluck('key')->all())->toBe(collect(JourneyStages::STARTING)->pluck(0)->all());

    $stages->rename($owner, stage('worker'), 'Church worker');
    $confirmed = $stages->add($owner, 'Confirmed');
    expect(fn () => $stages->add($owner, 'confirmed'))->toThrow(MemberException::class, 'already a stage');
    $ids = JourneyStage::query()->orderBy('position')->pluck('id')->all();
    array_splice($ids, array_search($confirmed->id, $ids), 1);
    array_splice($ids, 5, 0, [$confirmed->id]);
    $stages->order($owner, $ids);

    expect(JourneyStage::query()->orderBy('position')->pluck('name')->all())
        ->toBe(['First-timer', 'Visitor', 'Regular attender', 'Member', 'Baptised', 'Confirmed', 'Church worker'])
        ->and(stage('worker')->name)->toBe('Church worker');

    $stages->close($owner, $confirmed, 'Not used here');
    expect($confirmed->fresh()->is_active)->toBeFalse();
});

it('lets only someone who manages members church-wide change the journey', function () {
    [$church, $owner, $district, $lamashegu] = churchWithAssemblies();
    $pastor = staffWith($owner, 'pastor', $lamashegu, 'pastor@example.test');

    expect(fn () => app(JourneyStages::class)->add($pastor, 'Ordained'))->toThrow(MemberException::class, 'whole church');
});

it('adds a member at an assembly with a number, a milestone and a household, and keeps names out of the audit trail', function () {
    [$church, $owner, $district, $lamashegu] = churchWithAssemblies();
    $members = app(Members::class);

    $ama = $members->add($owner, $lamashegu, ['first_name' => ' Ama ', 'last_name' => 'Mensah', 'phone' => '024 123 4567', 'email' => 'Ama@Example.test',
        'date_of_birth' => '1990-05-04', 'gender' => 'female'], stage('member'), ['name' => 'Mensah family'], '2020-01-12');
    $kofi = $members->add($owner, $lamashegu, ['first_name' => 'Kofi', 'last_name' => 'Mensah'], stage('baptised'), ['id' => $ama->household_id, 'role' => 'spouse']);

    expect($ama->reference())->toBe('M00001')->and($kofi->reference())->toBe('M00002')
        ->and($ama->first_name)->toBe('Ama')->and($ama->email)->toBe('ama@example.test')
        ->and($ama->household->name)->toBe('Mensah family')->and($ama->household_role)->toBe('head')
        ->and($kofi->household_id)->toBe($ama->household_id)->and($kofi->household_role)->toBe('spouse')
        ->and($ama->milestones()->first()->reached_on->toDateString())->toBe('2020-01-12');

    $audit = DB::table('audit_events')->whereIn('action', ['member.created', 'household.created'])->pluck('changes')->implode(' ');
    expect($audit)->not->toContain('Ama')->not->toContain('Mensah')->not->toContain('024 123')->and($audit)->toContain('[redacted]');
    expect(DB::table('outbox_events')->where('aggregate_id', $ama->id)->exists())->toBeTrue();

    expect(fn () => $members->add($owner, $church->headOffice(), ['first_name' => 'A', 'last_name' => 'B'], stage('member')))
        ->toThrow(MemberException::class, 'open assembly')
        ->and(fn () => $members->add($owner, $lamashegu, ['first_name' => 'A', 'last_name' => ''], stage('member')))->toThrow(MemberException::class, 'last name')
        ->and(fn () => $members->add($owner, $lamashegu, ['first_name' => 'A', 'last_name' => 'B', 'date_of_birth' => now()->addDay()->toDateString()], stage('member')))
        ->toThrow(MemberException::class, 'future');
});

it('shows members only at the assembly where a role is held, or below it', function () {
    [$church, $owner, $district, $lamashegu, $bolga] = churchWithAssemblies();
    $members = app(Members::class);
    $ama = $members->add($owner, $lamashegu, ['first_name' => 'Ama', 'last_name' => 'Mensah'], stage('member'));
    $members->add($owner, $bolga, ['first_name' => 'Abena', 'last_name' => 'Atia'], stage('member'));
    $pastor = staffWith($owner, 'district_pastor', $district, 'pastor@example.test');
    $clerk = staffWith($owner, 'data_clerk', $bolga, 'clerk@example.test');

    $this->actingAs($pastor)->getJson('/api/members')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('rows.0.name', 'Ama Mensah');
    $this->actingAs($clerk)->getJson("/api/members/{$ama->id}")->assertNotFound();
    expect(fn () => $members->setStage($clerk, $ama, stage('worker')))->toThrow(MemberException::class, 'may not');
    $this->actingAs($clerk)->getJson('/api/search?q=ama')->assertOk()->assertJsonCount(0, 'results');
    $this->actingAs($pastor)->getJson('/api/search?q=M00001')->assertOk()->assertJsonPath('results.0.title', 'Ama Mensah');
});

it('finds members by name, number or phone, filters by stage and place, and pages the list', function () {
    [$church, $owner, $district, $lamashegu, $bolga] = churchWithAssemblies();
    $members = app(Members::class);
    foreach (range(1, 12) as $i) {
        $members->add($owner, $i % 2 ? $lamashegu : $bolga, ['first_name' => "Person{$i}", 'last_name' => 'Test', 'phone' => '020 000 00'.str_pad((string) $i, 2, '0', STR_PAD_LEFT)],
            stage($i <= 3 ? 'first_timer' : 'member'));
    }

    $this->actingAs($owner)->getJson('/api/members?per_page=5&page=3')->assertOk()->assertJsonPath('total', 12)->assertJsonCount(2, 'rows');
    $this->actingAs($owner)->getJson('/api/members?q=person1')->assertJsonPath('total', 4); // 1, 10, 11, 12
    $this->actingAs($owner)->getJson('/api/members?q=M00007')->assertJsonPath('total', 1)->assertJsonPath('rows.0.first_name', 'Person7');
    $this->actingAs($owner)->getJson('/api/members?q=0200000009')->assertJsonPath('total', 1);
    $this->actingAs($owner)->getJson('/api/members?stage_key=first_timer')->assertJsonPath('total', 3);
    $this->actingAs($owner)->getJson("/api/members?unit_id={$district->id}")->assertJsonPath('total', 6);
    $this->actingAs($owner)->getJson('/api/members/similar?first_name=person7&last_name=TEST')->assertJsonCount(1);
    $this->actingAs($owner)->getJson('/api/members/similar?first_name=New&last_name=Name&phone=%2B233%2020%20000%200007')->assertJsonCount(1);
});

it('moves people along the journey, changes their status with a reason, and transfers them', function () {
    [$church, $owner, $district, $lamashegu, $bolga] = churchWithAssemblies();
    $members = app(Members::class);
    $ama = $members->add($owner, $lamashegu, ['first_name' => 'Ama', 'last_name' => 'Mensah'], stage('visitor'), ['name' => 'Mensah family']);

    $members->setStage($owner, $ama, stage('baptised'), '2026-04-05');
    expect($ama->fresh()->stage->key)->toBe('baptised')->and($ama->milestones()->count())->toBe(2);

    $members->setStatus($owner, $ama, 'moved_away', '2026-11-01', 'Moved to Kumasi');
    expect($ama->fresh()->status)->toBe('moved_away')->and(DB::table('audit_events')->where('action', 'member.status_changed')->value('reason'))->toBe('Moved to Kumasi');
    expect(fn () => $members->setStatus($owner, $ama, 'erased', null, 'x'))->toThrow(MemberException::class);

    $members->transfer($owner, $ama, $bolga, 'Joined the Bolgatanga assembly');
    expect($ama->fresh()->unit_id)->toBe($bolga->id)->and($ama->fresh()->household_id)->toBeNull();
});

it('keeps every consent given or withdrawn, the newest holding', function () {
    [$church, $owner, $district, $lamashegu] = churchWithAssemblies();
    $members = app(Members::class);
    $ama = $members->add($owner, $lamashegu, ['first_name' => 'Ama', 'last_name' => 'Mensah'], stage('member'));

    $members->recordConsent($owner, $ama, 'messages', true, 'form');
    $this->travel(1)->minutes();
    $members->recordConsent($owner, $ama, 'messages', false, 'spoken', 'Asked us to stop');

    $now = Members::currentConsents($ama);
    expect($now['messages']->granted)->toBeFalse()->and($now['photos'])->toBeNull()->and($ama->consents()->count())->toBe(2)
        ->and(DB::table('audit_events')->where('action', 'member.consent_withdrawn')->exists())->toBeTrue();
    expect(fn () => $members->recordConsent($owner, $ama, 'everything', true, 'form'))->toThrow(MemberException::class);
});

it('gives follow-ups to staff who may see the person, tells them, and closes them with what came of it', function () {
    [$church, $owner, $district, $lamashegu, $bolga] = churchWithAssemblies();
    $members = app(Members::class);
    $followUps = app(FollowUps::class);
    $visitor = $members->add($owner, $lamashegu, ['first_name' => 'Yaw', 'last_name' => 'Boateng', 'first_visit_on' => now()->toDateString()], stage('first_timer'));
    $elder = staffWith($owner, 'elder', $lamashegu, 'elder@example.test');
    $away = staffWith($owner, 'elder', $bolga, 'away@example.test');

    $this->actingAs($owner)->getJson('/api/portal')->assertJsonFragment(['label' => 'First-timers nobody is following up', 'count' => 1]);
    expect(fn () => $followUps->add($owner, $visitor, 'call', null, $away))->toThrow(MemberException::class, 'may not see members');

    $f = $followUps->add($owner, $visitor, 'call', now()->toDateString(), $elder);
    expect($elder->notifications()->count())->toBe(1)->and($elder->notifications()->first()->data['body'])->not->toContain('Boateng');
    $this->actingAs($elder)->getJson('/api/portal')->assertJsonFragment(['label' => 'Your follow-ups due', 'count' => 1]);
    $this->actingAs($elder)->getJson('/api/follow-ups')->assertOk()->assertJsonCount(1)->assertJsonPath('0.member.name', 'Yaw Boateng');

    // The elder may not manage members, but closes their own follow-up; what was said stays out of the audit trail.
    $this->actingAs($elder)->postJson("/api/follow-ups/{$f->id}/done", ['outcome' => 'Came again on Sunday; wants to join the choir'])->assertOk();
    expect($f->fresh()->status)->toBe('done')->and(DB::table('audit_events')->where('action', 'follow_up.done')->value('changes'))->not->toContain('choir');
    $this->actingAs($elder)->postJson("/api/follow-ups/{$f->id}/done", ['outcome' => 'again'])->assertStatus(422);
});

it('adds a first-timer and their follow-up in one step through the API', function () {
    [$church, $owner, $district, $lamashegu] = churchWithAssemblies();
    $elder = staffWith($owner, 'elder', $lamashegu, 'elder@example.test');

    $r = $this->actingAs($owner)->postJson('/api/members', ['first_name' => 'Esi', 'last_name' => 'Owusu', 'phone' => '0551234567', 'unit_id' => $lamashegu->id,
        'stage_id' => stage('first_timer')->id, 'first_visit_on' => now()->toDateString(), 'invited_by' => 'Ama Mensah',
        'follow_up' => ['kind' => 'visit', 'assigned_to' => $elder->id]])->assertCreated();
    $r->assertJsonPath('reference', 'M00001')->assertJsonPath('follow_ups.0.assignee.name', $elder->name)->assertJsonPath('can.change', true);

    // A follow-up that cannot be given undoes the whole step.
    $this->actingAs($owner)->postJson('/api/members', ['first_name' => 'No', 'last_name' => 'Body', 'unit_id' => $lamashegu->id, 'stage_id' => stage('first_timer')->id,
        'follow_up' => ['kind' => 'fly']])->assertStatus(422);
    expect(Member::query()->where('first_name', 'No')->exists())->toBeFalse();
});

it('erases a person on request: personal details, snapshots and bell messages go; numbers and dates stay', function () {
    [$church, $owner, $district, $lamashegu] = churchWithAssemblies();
    $members = app(Members::class);
    $ama = $members->add($owner, $lamashegu, ['first_name' => 'Ama', 'last_name' => 'Mensah', 'phone' => '0241234567', 'address' => 'House 4, Lamashegu'],
        stage('member'), ['name' => 'Mensah family']);
    $members->recordConsent($owner, $ama, 'records', true, 'form', 'Signed by Ama Mensah');
    $elder = staffWith($owner, 'elder', $lamashegu, 'elder@example.test');
    $f = app(FollowUps::class)->add($owner, $ama, 'visit', null, $elder);
    app(FollowUps::class)->done($elder, $f, 'Visited Ama at home');
    $clerk = staffWith($owner, 'data_clerk', $lamashegu, 'clerk@example.test');

    expect(RoleCatalog::needsTwoStep(['members.erase']))->toBeTrue();
    expect(fn () => $members->erase($clerk, $ama, 'Asked'))->toThrow(MemberException::class, 'may not');
    $this->actingAs($owner)->postJson("/api/members/{$ama->id}/erase", ['reason' => 'Asked in writing', 'confirm' => 'M00002'])->assertStatus(422);
    $this->actingAs($owner)->postJson("/api/members/{$ama->id}/erase", ['reason' => 'Asked in writing', 'confirm' => 'm00001'])->assertOk()
        ->assertJsonPath('status', 'erased')->assertJsonPath('phone', null)->assertJsonPath('can.change', false);

    $ama->refresh();
    expect($ama->name())->toBe('Erased record')->and($ama->address)->toBeNull()->and($ama->household_id)->toBeNull()
        ->and($ama->milestones()->count())->toBe(1)->and($ama->consents()->first()->note)->toBeNull()->and($f->fresh()->outcome)->toBeNull()
        ->and(DB::table('households')->value('name'))->toBe('Erased household')
        ->and($elder->notifications()->count())->toBe(0);
    $everything = DB::table('outbox_events')->pluck('payload')->implode(' ').DB::table('audit_events')->pluck('changes')->implode(' ');
    expect($everything)->not->toContain('Mensah')->not->toContain('0241234567')->not->toContain('Lamashegu"')->not->toContain('Visited Ama');
    expect(fn () => $members->setStage($owner, $ama, stage('worker')))->toThrow(MemberException::class, 'erased');
});

it('gives the person everything held on them, and writes that to the audit trail', function () {
    [$church, $owner, $district, $lamashegu] = churchWithAssemblies();
    $ama = app(Members::class)->add($owner, $lamashegu, ['first_name' => 'Ama', 'last_name' => 'Mensah'], stage('member'));

    $r = $this->actingAs($owner)->get("/api/members/{$ama->id}/data")->assertOk()->assertHeader('Content-Disposition', 'attachment; filename="M00001-data.json"');
    expect(json_decode($r->getContent(), true)['first_name'])->toBe('Ama')
        ->and(DB::table('audit_events')->where('action', 'member.data_exported')->exists())->toBeTrue();
});

it('puts members on the menu, in Create, and exports the list as the person sees it', function () {
    [$church, $owner, $district, $lamashegu, $bolga] = churchWithAssemblies();
    app(Members::class)->add($owner, $lamashegu, ['first_name' => 'Ama', 'last_name' => 'Mensah'], stage('member'));
    app(Members::class)->add($owner, $bolga, ['first_name' => 'Abena', 'last_name' => 'Atia'], stage('member'));
    $pastor = staffWith($owner, 'district_pastor', $district, 'pastor@example.test');

    $shell = $this->actingAs($pastor)->getJson('/api/shell')->assertOk()->json();
    expect(collect($shell['menu']['tabs'])->flatMap(fn ($t) => collect($t['sections'][0]['groups'])->flatMap(fn ($g) => collect($g['items'])->pluck('url')))->all())
        ->toContain('/members', '/follow-ups', '/journey')
        ->and(collect($shell['menu']['create'])->flatMap(fn ($g) => collect($g['items'])->pluck('url'))->all())->toContain('/members?new=visitor');

    $csv = $this->actingAs($pastor)->get('/api/export/members?format=csv')->assertOk()->getContent();
    expect($csv)->toContain('Mensah')->not->toContain('Atia');
    $this->actingAs($pastor)->getJson('/api/roles')->assertJsonFragment(['key' => 'members.erase'])->assertJsonMissing(['key' => 'attendance.record']);
});
