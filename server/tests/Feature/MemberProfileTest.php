<?php

use App\Domain\MemberApp\MemberPush;
use App\Domain\MemberApp\MemberSignIn;
use App\Models\ChurchUnit;
use App\Models\MemberChange;
use App\Models\PushSubscription;
use Illuminate\Support\Facades\DB;

// Part 11a: a member's own details and family in the member app; changes wait for the office (owner 2026-12-11);
// notifications on the member's phone.

beforeEach(fn () => MemberPush::$sent = []);
afterEach(fn () => MemberPush::$sent = null);

/** A household: Kofi (head), Efua (spouse), Kojo (child), Yaa (relative); plus Yaw elsewhere. Kofi is signed in. */
function family(): array
{
    [$owner, $lamashegu, $add] = memberAppChurch();
    $kofi = $add('Kofi', '0243334444', null, ['name' => 'Mensah household', 'role' => 'head']);
    $efua = $add('Efua', null, null, ['id' => $kofi->household_id, 'role' => 'spouse']);
    $kojo = $add('Kojo', null, null, ['id' => $kofi->household_id, 'role' => 'child']);
    $yaa = $add('Yaa', null, null, ['id' => $kofi->household_id, 'role' => 'relative']);
    $yaw = $add('Yaw', '0245556666');
    $account = app(MemberSignIn::class)->accountFor($kofi);
    test()->actingAs($account, 'member');

    return compact('owner', 'lamashegu', 'kofi', 'efua', 'kojo', 'yaa', 'yaw', 'account');
}

it('shows the member their details, their household and the children they look after', function () {
    ['kofi' => $kofi, 'kojo' => $kojo] = family();
    DB::table('members')->where('id', $kofi->id)->update(['care_notes' => 'Pastoral note']);

    $p = $this->getJson('/my-api/profile')->assertOk()->json();
    expect($p['me']['details']['first_name'])->toBe('Kofi')->and($p['me']['details'])->not->toHaveKey('care_notes')
        ->and($p['me']['assembly'])->toBe('Lamashegu Assembly')
        ->and(array_column($p['household']['people'], 'first_name'))->toBe(['Efua', 'Kojo', 'Yaa'])
        ->and(array_column($p['children'], 'id'))->toBe([$kojo->id]);
});

it('gives a child no view of the family\'s details', function () {
    ['kojo' => $kojo] = family();
    $this->actingAs(app(MemberSignIn::class)->accountFor($kojo), 'member');
    expect($this->getJson('/my-api/profile')->assertOk()->json('children'))->toBe([]);
});

it('sends changes to the office, which approves them; the member is told on their phone', function () {
    ['owner' => $owner, 'kofi' => $kofi, 'kojo' => $kojo, 'account' => $account] = family();
    $this->postJson('/my-api/push/subscriptions', ['endpoint' => 'https://push.example.test/abc', 'keys' => ['p256dh' => 'BPub', 'auth' => 'au']])->assertCreated();

    $this->postJson('/my-api/profile/changes', ['member_id' => $kofi->id, 'details' => ['phone' => '0243334444']])->assertStatus(422); // nothing new
    $this->postJson('/my-api/profile/changes', ['member_id' => $kofi->id, 'details' => ['phone' => '0209998888', 'care_notes' => 'x']])->assertCreated();
    $this->postJson('/my-api/profile/changes', ['member_id' => $kojo->id, 'details' => ['allergies' => 'Peanuts']])->assertCreated();
    // A second request for the same person replaces the one still waiting.
    $this->postJson('/my-api/profile/changes', ['member_id' => $kofi->id, 'details' => ['phone' => '0207776666', 'email' => 'Kofi@Example.test']])->assertCreated();
    expect(MemberChange::query()->where('status', 'pending')->count())->toBe(2);
    expect($kofi->fresh()->phone)->toBe('0243334444'); // nothing changes until the office approves

    $waiting = $this->actingAs($owner)->getJson('/api/member-changes')->assertOk()->json();
    expect($waiting)->toHaveCount(2);
    $mine = collect($waiting)->firstWhere('member.id', $kofi->id);
    expect($mine['changes'])->toEqual([['field' => 'phone', 'from' => '0243334444', 'to' => '0207776666'],
        ['field' => 'email', 'from' => null, 'to' => 'kofi@example.test']]);

    $this->postJson("/api/member-changes/{$mine['id']}/approve")->assertOk()->assertJsonPath('status', 'approved');
    expect($kofi->fresh()->phone)->toBe('0207776666')->and($kofi->fresh()->email)->toBe('kofi@example.test')
        ->and(MemberPush::$sent)->toHaveCount(1)->and(MemberPush::$sent[0]['accounts'])->toBe([$account->id]);
    $this->postJson("/api/member-changes/{$mine['id']}/approve")->assertStatus(422);

    // The audit keeps who did what, never the values.
    $rows = DB::table('audit_events')->whereIn('action', ['member_change.asked', 'member_change.approved', 'member.updated'])->get();
    expect($rows->pluck('action')->all())->toContain('member_change.asked', 'member_change.approved', 'member.updated')
        ->and($rows->pluck('changes')->implode(' '))->not->toContain('0207776666');
});

it('lets the office decline with a reason the member sees', function () {
    ['owner' => $owner, 'kofi' => $kofi, 'account' => $account] = family();
    $id = $this->postJson('/my-api/profile/changes', ['member_id' => $kofi->id, 'details' => ['last_name' => 'Asante']])->json('id');

    $this->actingAs($owner)->postJson("/api/member-changes/{$id}/decline", ['reason' => ''])->assertStatus(422);
    $this->postJson("/api/member-changes/{$id}/decline", ['reason' => 'Bring your marriage certificate to the office.'])->assertOk();
    expect($kofi->fresh()->last_name)->toBe('Mensah');

    $this->actingAs($account, 'member');
    expect($this->getJson('/my-api/profile')->json('last_decision'))->toMatchArray(['status' => 'declined', 'reason' => 'Bring your marriage certificate to the office.']);
});

it('keeps members to their own records and their children\'s', function () {
    ['kofi' => $kofi, 'efua' => $efua, 'yaa' => $yaa, 'yaw' => $yaw] = family();
    foreach ([$efua, $yaa, $yaw] as $other) {
        $this->postJson('/my-api/profile/changes', ['member_id' => $other->id, 'details' => ['phone' => '0201112222']])->assertStatus(422);
    }
    $this->postJson('/my-api/profile/changes', ['member_id' => $kofi->id, 'details' => ['email' => 'not-an-address']])->assertStatus(422);
    expect(MemberChange::query()->count())->toBe(0);
});

it('lets a member withdraw their own waiting request', function () {
    ['kofi' => $kofi] = family();
    $id = $this->postJson('/my-api/profile/changes', ['member_id' => $kofi->id, 'details' => ['occupation' => 'Teacher']])->json('id');
    $this->deleteJson("/my-api/profile/changes/{$id}")->assertOk()->assertJsonPath('status', 'withdrawn');
    $this->deleteJson("/my-api/profile/changes/{$id}")->assertStatus(422);
});

it('shows staff only the requests for members they may change', function () {
    ['owner' => $owner, 'kofi' => $kofi] = family();
    $bolga = ChurchUnit::query()->where('name', 'Bolgatanga Assembly')->sole();
    $id = $this->postJson('/my-api/profile/changes', ['member_id' => $kofi->id, 'details' => ['occupation' => 'Teacher']])->json('id');

    $outsider = staffWith($owner, 'pastor', $bolga, 'bolga@example.test');
    nextRequest();
    expect($this->actingAs($outsider)->getJson('/api/member-changes')->assertOk()->json())->toBe([]);
    $this->postJson("/api/member-changes/{$id}/approve")->assertStatus(422);
    expect($kofi->fresh()->occupation)->toBeNull();
});

it('keeps a phone\'s notification address once, and forgets it when asked', function () {
    ['account' => $account] = family();
    $key = $this->getJson('/my-api/push/key')->assertOk()->json('key');
    expect(strlen($key))->toBe(87)->and($this->getJson('/my-api/push/key')->json('key'))->toBe($key);

    $sub = ['endpoint' => 'https://push.example.test/abc', 'keys' => ['p256dh' => 'BPub', 'auth' => 'au']];
    $this->postJson('/my-api/push/subscriptions', $sub)->assertCreated();
    $this->postJson('/my-api/push/subscriptions', $sub)->assertCreated();
    $this->postJson('/my-api/push/subscriptions', ['endpoint' => 'http://push.example.test/x'] + $sub)->assertStatus(422);
    expect(PushSubscription::query()->where('member_account_id', $account->id)->count())->toBe(1);
    $this->deleteJson('/my-api/push/subscriptions', ['endpoint' => $sub['endpoint']])->assertOk();
    expect(PushSubscription::query()->count())->toBe(0);
});
