<?php

use App\Domain\Attendance\AttendanceException;
use App\Domain\Attendance\CheckIns;
use App\Domain\Attendance\Children;
use App\Domain\Attendance\Services;
use App\Domain\Members\MemberException;
use App\Domain\Members\Members;
use App\Models\Attendance;
use App\Models\ChildCheckin;
use App\Models\Member;
use App\Models\Service;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

// Part 2b: services, check-in by member card and by name, the ushers' headcount, and children's check-in with one
// pick-up code per family visit, labels, the code by e-mail, and the photo check of who may collect a child.

/** Lamashegu with a Sunday service (children's check-in on), a toddlers' room for 5, and a family: Ama and her son. */
function sundayAtLamashegu(): array
{
    [$church, $owner, $district, $lamashegu, $bolga] = churchWithAssemblies();
    $members = app(Members::class);
    $ama = $members->add($owner, $lamashegu, ['first_name' => 'Ama', 'last_name' => 'Mensah', 'email' => 'ama@example.test'], stage('member'), ['name' => 'Mensah family']);
    $kojo = $members->add($owner, $lamashegu, ['first_name' => 'Kojo', 'last_name' => 'Mensah', 'date_of_birth' => now()->subYears(3)->toDateString(),
        'allergies' => 'Peanuts'], stage('member'), ['id' => $ama->household_id, 'role' => 'child']);
    $time = app(Services::class)->addTime($owner, $lamashegu, 'First service', (int) now()->dayOfWeek, '08:00', true);
    $room = app(Children::class)->addRoom($owner, $lamashegu, 'Toddlers', 2, 4, 5);
    $service = app(Services::class)->startFromTime($owner, $time);

    return compact('church', 'owner', 'district', 'lamashegu', 'bolga', 'ama', 'kojo', 'time', 'room', 'service');
}

it('starts one service per regular time and day, and one-off services by hand', function () {
    ['owner' => $owner, 'lamashegu' => $lamashegu, 'time' => $time, 'service' => $service] = sundayAtLamashegu();
    $services = app(Services::class);

    expect($services->startFromTime($owner, $time)->id)->toBe($service->id)
        ->and($service->name)->toBe('First service')->and($service->has_children)->toBeTrue()->and($service->held_on->isToday())->toBeTrue();

    $crusade = $services->start($owner, $lamashegu, 'Crusade night', null, '18:30', false);
    expect($crusade->service_time_id)->toBeNull()->and(Service::query()->count())->toBe(2);
    expect(fn () => $services->start($owner, $lamashegu, 'Too far ahead', now()->addDays(10)->toDateString(), null, false))
        ->toThrow(AttendanceException::class, 'up to a week ahead');
    expect(fn () => $services->addTime($owner, $lamashegu, 'Bad', 0, '8am', false))->toThrow(AttendanceException::class, 'hours and minutes');
});

it('checks people in by card and by name once, keeps mistakes marked, and only while the service is open', function () {
    ['owner' => $owner, 'lamashegu' => $lamashegu, 'bolga' => $bolga, 'ama' => $ama, 'service' => $service] = sundayAtLamashegu();
    $checkIns = app(CheckIns::class);
    $members = app(Members::class);
    $visitor = $members->add($owner, $bolga, ['first_name' => 'Yaw', 'last_name' => 'Atia'], stage('member'));
    $deacon = staffWith($owner, 'deacon', $lamashegu, 'deacon@example.test');

    [$a, $already] = $checkIns->byName($deacon, $service, $ama);
    expect($already)->toBeFalse()->and($a->how)->toBe('name');
    [, $again] = $checkIns->byName($deacon, $service, $ama);
    expect($again)->toBeTrue()->and(Attendance::query()->count())->toBe(1);

    // A member of another assembly is checked in with their card, not looked up by name.
    expect(fn () => $checkIns->byName($deacon, $service, $visitor))->toThrow(AttendanceException::class, 'Scan their member card');
    $code = $checkIns->cardCode($owner, $visitor);
    [$b, , $found] = $checkIns->byCard($deacon, $service, CheckIns::CARD_PREFIX.strtolower($code));
    expect($found->id)->toBe($visitor->id)->and($b->how)->toBe('card');
    $checkIns->cardCode($owner, $visitor, true);
    expect(fn () => $checkIns->byCard($deacon, $service, CheckIns::CARD_PREFIX.$code))->toThrow(AttendanceException::class, 'not known here');

    $checkIns->remove($deacon, $b, 'Scanned the wrong card');
    expect($b->fresh()->removed_at)->not->toBeNull();
    [, $revived] = $checkIns->byName($owner, $service, $visitor);
    expect($revived)->toBeFalse()->and($b->fresh()->removed_at)->toBeNull();

    app(Services::class)->headcount($deacon, $service, 120, 35);
    app(Services::class)->close($deacon, $service);
    expect(fn () => $checkIns->byName($deacon, $service, $ama))->toThrow(AttendanceException::class, 'closed');
    $outsider = staffWith($owner, 'deacon', $bolga, 'bolga-deacon@example.test');
    expect(fn () => app(Services::class)->reopen($outsider, $service, 'x'))->toThrow(AttendanceException::class, 'may not');
    // The card code is a key to someone's attendance: it never reaches the audit trail.
    expect(DB::table('audit_events')->pluck('changes')->implode(' '))->not->toContain($code);
});

it('checks a family\'s children in with one code, e-mails it, fills rooms only to capacity, and keeps the service open until they are collected', function () {
    ['owner' => $owner, 'lamashegu' => $lamashegu, 'ama' => $ama, 'kojo' => $kojo, 'room' => $room, 'service' => $service] = sundayAtLamashegu();
    $children = app(Children::class);
    $members = app(Members::class);
    $esi = $members->add($owner, $lamashegu, ['first_name' => 'Esi', 'last_name' => 'Mensah', 'date_of_birth' => now()->subYears(4)->toDateString()], stage('member'),
        ['id' => $ama->household_id, 'role' => 'child']);

    expect($children->suggestRoom($kojo, $lamashegu->id)?->id)->toBe($room->id);
    $r = $children->checkIn($owner, $service, [['child' => $kojo, 'room' => $room], ['child' => $esi, 'room' => $room]], $ama, null, true);

    expect($r['code'])->toMatch('/^[ACDEFHJKMNPRTUVWXY3479]{4}$/')->and($r['checkins'])->toHaveCount(2)
        ->and($r['checkins']->pluck('code')->unique()->all())->toBe([$r['code']])
        ->and($r['emailed_to'])->toBe('ama@example.test')
        ->and(Attendance::query()->where('how', 'children')->count())->toBe(2);
    $mail = app('mailer')->getSymfonyTransport()->messages();
    expect($mail)->toHaveCount(1)->and($mail[0]->getOriginalMessage()->getTextBody())->toContain($r['code'])->toContain('Kojo and Esi');

    expect(fn () => $children->checkIn($owner, $service, [['child' => $kojo, 'room' => $room]], $ama, null, false))->toThrow(AttendanceException::class, 'already checked in');
    $room->capacity = 2;
    $room->save();
    $third = $members->add($owner, $lamashegu, ['first_name' => 'Abena', 'last_name' => 'Owusu', 'date_of_birth' => now()->subYears(3)->toDateString()], stage('member'));
    expect(fn () => $children->checkIn($owner, $service, [['child' => $third, 'room' => $room]], null, 'Her aunt', false))->toThrow(AttendanceException::class, 'is full');
    expect(fn () => app(Services::class)->close($owner, $service))->toThrow(AttendanceException::class, '2 children are still checked in');
    // The pick-up code and the allergies never reach the audit trail.
    expect(DB::table('audit_events')->pluck('changes')->implode(' '))->not->toContain($r['code'])->not->toContain('Peanuts');
});

it('hands a child over only with the code and to someone on the list, or with a reason; wrong codes count and lock the code', function () {
    ['owner' => $owner, 'lamashegu' => $lamashegu, 'ama' => $ama, 'kojo' => $kojo, 'room' => $room, 'service' => $service] = sundayAtLamashegu();
    Storage::fake('local');
    $children = app(Children::class);
    $deacon = staffWith($owner, 'deacon', $lamashegu, 'deacon@example.test');
    $uncle = $children->addCollector($deacon, $kojo, null, 'Kwame Boateng', '0244000000', 'Uncle', UploadedFile::fake()->image('kwame.jpg'), true);
    expect(fn () => $children->addCollector($deacon, $kojo, null, 'Someone', null, 'Neighbour', UploadedFile::fake()->image('x.jpg'), false))
        ->toThrow(AttendanceException::class, 'agrees');
    Storage::disk('local')->assertExists($uncle->photo_path);

    $code = $children->checkIn($deacon, $service, [['child' => $kojo, 'room' => $room]], $ama, null, false)['code'];
    $checkin = ChildCheckin::query()->firstOrFail();
    expect($children->withCode($deacon, $service, strtolower($code))->pluck('id')->all())->toBe([$checkin->id]);

    $wrong = $code === 'AAAA' ? 'CCCC' : 'AAAA';
    expect(fn () => $children->collect($deacon, $checkin, $wrong, $uncle->id, null, null))->toThrow(AttendanceException::class, 'does not match');
    expect($checkin->fresh()->wrong_codes)->toBe(1);
    expect(fn () => $children->collect($deacon, $checkin->fresh(), $code, null, 'A stranger', null))->toThrow(AttendanceException::class, 'not on the list');
    expect(fn () => $children->collect($deacon, $checkin->fresh(), null, $uncle->id, null, null))->toThrow(AttendanceException::class, 'Without the code');

    $done = $children->collect($deacon, $checkin->fresh(), $code, $uncle->id, null, null);
    expect($done->status)->toBe('collected')->and($done->code_matched)->toBeTrue()->and($done->collector_id)->toBe($uncle->id);
    expect(fn () => $children->collect($deacon, $done, $code, $uncle->id, null, null))->toThrow(AttendanceException::class, 'already collected');
    app(Services::class)->close($deacon, $service);

    // A second visit: after five wrong codes the code no longer counts; staff release the child with a reason.
    $service2 = app(Services::class)->start($owner, $lamashegu, 'Evening service', null, '17:00', true);
    $code2 = $children->checkIn($deacon, $service2, [['child' => $kojo, 'room' => $room]], null, 'Grandma Akos', false)['code'];
    $c2 = ChildCheckin::query()->where('service_id', $service2->id)->firstOrFail();
    $c2->wrong_codes = 5;
    $c2->save();
    expect(fn () => $children->collect($deacon, $c2, $code2, 'brought', null, null))->toThrow(AttendanceException::class, 'Too many wrong codes');
    $released = $children->collect($deacon, $c2, null, 'brought', null, 'Grandma known to the staff; tag lost');
    expect($released->collector_name)->toBe('Grandma Akos')->and($released->code_matched)->toBeFalse()
        ->and(DB::table('audit_events')->where('action', 'child.released')->value('reason'))->toBe('Grandma known to the staff; tag lost');

    $children->removeCollector($deacon, $uncle, 'Parents asked');
    Storage::disk('local')->assertMissing($uncle->photo_path);
});

it('keeps a member\'s photo only with consent, drops it when consent is withdrawn, and erasing a child clears codes, photos and collectors', function () {
    ['owner' => $owner, 'ama' => $ama, 'kojo' => $kojo, 'room' => $room, 'service' => $service] = sundayAtLamashegu();
    Storage::fake('local');
    $members = app(Members::class);
    $children = app(Children::class);

    expect(fn () => $members->setPhoto($owner, $kojo, UploadedFile::fake()->image('kojo.png')))->toThrow(MemberException::class, 'consent for photos');
    $members->recordConsent($owner, $kojo, 'photos', true, 'guardian');
    $members->setPhoto($owner, $kojo, UploadedFile::fake()->image('kojo.png'));
    $path = $kojo->fresh()->photo_path;
    Storage::disk('local')->assertExists($path);
    $members->recordConsent($owner, $kojo, 'photos', false, 'guardian', 'Mother asked');
    expect($kojo->fresh()->photo_path)->toBeNull();
    Storage::disk('local')->assertMissing($path);

    $members->recordConsent($owner, $kojo, 'photos', true, 'guardian');
    $members->setPhoto($owner, $kojo->fresh(), UploadedFile::fake()->image('kojo2.png'));
    $photo = $kojo->fresh()->photo_path;
    $aunt = $children->addCollector($owner, $kojo, null, 'Adjoa Mensah', '0200000000', 'Aunt', UploadedFile::fake()->image('adjoa.jpg'), true);
    app(CheckIns::class)->cardCode($owner, $kojo);
    $children->checkIn($owner, $service, [['child' => $kojo, 'room' => $room]], null, 'Adjoa Mensah', false);
    $children->collect($owner, ChildCheckin::query()->firstOrFail(), ChildCheckin::query()->value('code'), $aunt->id, null, null);

    $members->erase($owner, $kojo->fresh(), 'Parents asked under Act 843');
    $kojo = Member::query()->findOrFail($kojo->id);
    expect($kojo->photo_path)->toBeNull()->and($kojo->card_code)->toBeNull()->and($kojo->allergies)->toBeNull()
        ->and($aunt->fresh()->is_active)->toBeFalse()->and($aunt->fresh()->phone)->toBeNull()
        ->and(ChildCheckin::query()->value('brought_by_name'))->toBeNull();
    Storage::disk('local')->assertMissing($photo);
    Storage::disk('local')->assertMissing($aunt->photo_path);
    expect(DB::table('outbox_events')->pluck('payload')->implode(' '))->not->toContain('Adjoa')->not->toContain('Peanuts');
});

it('serves today\'s services, the service page, check-in, pick-up, the absent list, the portal and exports to those allowed', function () {
    ['owner' => $owner, 'lamashegu' => $lamashegu, 'bolga' => $bolga, 'ama' => $ama, 'kojo' => $kojo, 'room' => $room, 'service' => $service] = sundayAtLamashegu();
    $deacon = staffWith($owner, 'deacon', $lamashegu, 'deacon@example.test');
    $bolgaPastor = staffWith($owner, 'pastor', $bolga, 'bolga@example.test');

    $today = $this->actingAs($deacon)->getJson('/api/services/today')->assertOk()->json();
    expect($today['open'][0]['id'])->toBe($service->id)->and($today['to_start'])->toBe([]);
    $this->actingAs($bolgaPastor)->getJson("/api/services/{$service->id}")->assertNotFound();

    $this->actingAs($deacon)->getJson("/api/services/{$service->id}/people?q=ama")->assertOk()->assertJsonPath('0.name', 'Ama Mensah')->assertJsonPath('0.checked_in', false);
    $this->actingAs($deacon)->postJson("/api/services/{$service->id}/check-in", ['member_id' => $ama->id])->assertCreated();
    $this->actingAs($deacon)->postJson("/api/services/{$service->id}/check-in", ['member_id' => $ama->id])->assertOk()->assertJsonPath('already', true);

    $family = $this->actingAs($deacon)->getJson("/api/services/{$service->id}/families?q=Ama")->assertOk()->json();
    expect($family)->toHaveCount(1)->and($family[0]['name'])->toBe('Kojo Mensah')->and($family[0]['suggested_room'])->toBe($room->id)
        ->and($family[0]['allergies'])->toBe('Peanuts')->and($family[0]['adults'][0]['name'])->toBe('Ama Mensah');
    $made = $this->actingAs($deacon)->postJson("/api/services/{$service->id}/children", ['children' => [['member_id' => $kojo->id, 'room_id' => $room->id]],
        'brought_by_member_id' => $ama->id, 'email_code' => false])->assertCreated()->json();
    expect($made['labels']['children'][0])->toMatchArray(['name' => 'Kojo Mensah', 'room' => 'Toddlers', 'allergies' => 'Peanuts', 'code' => $made['code']])
        ->and($made['labels']['parent']['children'])->toBe(['Kojo']);
    $this->actingAs($deacon)->getJson("/api/services/{$service->id}/pickup?code=ZZZZ")->assertStatus(422);
    $pick = $this->actingAs($deacon)->getJson("/api/services/{$service->id}/pickup?code={$made['code']}")->assertOk()->json();
    expect($pick[0]['brought_by'])->toBe('Ama Mensah');
    $this->actingAs($deacon)->postJson("/api/child-checkins/{$pick[0]['id']}/collect", ['code' => $made['code'], 'collector' => 'brought'])->assertOk();

    $page = $this->actingAs($deacon)->getJson("/api/services/{$service->id}")->assertOk()->json();
    expect($page['checked_in'])->toBe(2)->and($page['children'])->toBe(1)->and($page['can']['record'])->toBeTrue();

    // Someone last seen four weeks ago shows as not seen lately (only where attendance is being recorded).
    $old = app(Services::class)->start($owner, $lamashegu, 'Old service', now()->subWeeks(4)->toDateString(), null, false);
    $kofi = app(Members::class)->add($owner, $lamashegu, ['first_name' => 'Kofi', 'last_name' => 'Owusu'], stage('member'));
    app(CheckIns::class)->byName($owner, $old, $kofi);
    $absent = $this->actingAs($owner)->getJson('/api/attendance/absent?weeks=3')->assertOk()->json('rows');
    expect(collect($absent)->pluck('name')->all())->toBe(['Kofi Owusu']);
    $this->actingAs($deacon)->getJson('/api/attendance/absent')->assertForbidden();

    // A child left from an earlier day is flagged on the portal.
    $children = app(Children::class);
    $children->checkIn($owner, Service::query()->whereKey($old->id)->firstOrFail()->forceFill(['has_children' => true]), [['child' => $kojo, 'room' => $room]], $ama, null, false);
    $reminders = collect($this->actingAs($deacon)->getJson('/api/portal')->assertOk()->json('reminders'));
    expect($reminders->firstWhere('label', 'Children still checked in from an earlier day')['count'] ?? 0)->toBe(1);

    $shell = $this->actingAs($deacon)->getJson('/api/shell')->assertOk()->json();
    expect(collect($shell['menu']['tabs'])->flatMap(fn ($t) => collect($t['sections'][0]['groups'])->flatMap(fn ($g) => collect($g['items'])->pluck('url')))->all())
        ->toContain('/check-in', '/children', '/services', '/attendance-setup')->not->toContain('/attendance-report');
    $csv = $this->actingAs($owner)->get('/api/export/services?format=csv')->assertOk()->getContent();
    expect($csv)->toContain('First service')->toContain('Old service');
    $card = $this->actingAs($owner)->getJson("/api/members/{$ama->id}/card")->assertOk()->json();
    expect($card['qr'])->toStartWith('data:image/svg+xml;base64,')->and($card['reference'])->toBe('GCI-M00001');
});
