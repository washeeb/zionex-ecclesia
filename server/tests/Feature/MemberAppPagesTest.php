<?php

use App\Domain\MemberApp\MemberProfile;
use App\Domain\MemberApp\MemberSignIn;

// Part 11a: the member app's page, install details and church info; the office's menu and reminder.

it('installs as the church\'s own app, at /my/', function () {
    memberAppChurch();
    $m = $this->get('/my/manifest.webmanifest')->assertOk()->assertHeader('Content-Type', 'application/manifest+json')->json();
    expect($m)->toMatchArray(['start_url' => '/my/', 'scope' => '/my/', 'id' => '/my/'])->and($m['name'])->toContain('Grace');
});

it('tells the sign-in page the church and whether codes come by SMS, only when licensed', function () {
    memberAppChurch(sms: false);
    $this->getJson('/my-api/info')->assertOk()->assertJsonPath('sms', false)->assertJsonMissingPath('id');
});

it('stays shut without the licence', function () {
    memberAppChurch(['media']);
    $this->getJson('/my-api/info')->assertNotFound();
});

it('puts the approvals page in the office menu and the count on the home page, for those who change members', function () {
    [$owner, $lamashegu, $add] = memberAppChurch();
    $ama = $add('Ama', '0241112222');
    app(MemberProfile::class)->ask(app(MemberSignIn::class)->accountFor($ama), $ama->id, ['occupation' => 'Nurse']);

    $pages = collect($this->actingAs($owner)->getJson('/api/shell')->assertOk()->json('menu.tabs'))
        ->flatMap(fn ($t) => collect($t['sections'])->flatMap(fn ($s) => collect($s['groups'])->flatMap(fn ($g) => $g['items'])))->pluck('url');
    expect($pages)->toContain('/member-changes');
    $reminder = collect($this->getJson('/api/portal')->assertOk()->json('reminders'))->firstWhere('url', '/member-changes');
    expect($reminder['count'])->toBe(1)->and($reminder['urgent'])->toBeTrue();

    $deacon = staffWith($owner, 'deacon', $lamashegu, 'deacon@example.test');
    nextRequest();
    $pages = collect($this->actingAs($deacon)->getJson('/api/shell')->json('menu.tabs'))
        ->flatMap(fn ($t) => collect($t['sections'])->flatMap(fn ($s) => collect($s['groups'])->flatMap(fn ($g) => $g['items'])))->pluck('url');
    expect($pages)->not->toContain('/member-changes');
});
