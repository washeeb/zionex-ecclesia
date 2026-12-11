<?php

use App\Domain\Members\Members;
use App\Domain\Messages\Messaging;
use App\Mail\MemberSignInLink;
use App\Models\Member;
use App\Models\MemberAccount;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

// Part 11a: members sign in to the member app (owner 2026-12-11): a code by SMS, a link by e-mail, a password, a
// passkey; anyone on the register; apart from staff.

/** A church licensed for the member app, with SMS set up and members at Lamashegu. Returns [owner, lamashegu, add(name, phone, email)]. */
function memberAppChurch(array $features = ['member_app'], bool $sms = true): array
{
    [, $owner, , $lamashegu] = churchWithAssemblies(['features' => $features]);
    if ($sms) {
        app(Messaging::class)->saveSettings($owner, ['sms_provider' => 'arkesel', 'sms_sender' => 'Grace', 'keys' => ['api_key' => 'ark-key-1234'],
            'country_code' => '233', 'audience_rule' => 'not_refused']);
    }
    $add = fn (string $first, ?string $phone = null, ?string $email = null) => app(Members::class)->add($owner, $lamashegu,
        ['first_name' => $first, 'last_name' => 'Mensah', 'phone' => $phone, 'email' => $email], stage('member'));

    return [$owner, $lamashegu, $add];
}

/** Fake the SMS provider; returns the texts sent, newest last. */
function smsInbox(): ArrayObject
{
    $sent = new ArrayObject;
    Http::fake(['sms.arkesel.com/api/v2/sms/send' => function (HttpRequest $r) use ($sent) {
        $sent[] = ['to' => $r['recipients'][0], 'text' => $r['message']];

        return Http::response(['status' => 'success', 'data' => [['recipient' => $r['recipients'][0], 'id' => 'id-1']]]);
    }]);

    return $sent;
}

/** As the next request on a real server: nothing remembered in this process but the session (guards, users). */
function nextRequest(): void
{
    config(['auth.defaults.guard' => 'web']);
    app('auth')->forgetGuards();
}

function codeIn(string $text): string
{
    preg_match('/\b(\d{6})\b/', $text, $m);

    return $m[1];
}

it('stays shut unless the licence names the member app', function () {
    memberAppChurch(['media']);
    $this->postJson('/my-api/auth/send', ['to' => '0241112222'])->assertNotFound();
});

it('signs a member in with a code by SMS, keeping them apart from staff', function () {
    [, , $add] = memberAppChurch();
    $ama = $add('Ama', '024 111 2222');
    $inbox = smsInbox();

    $this->postJson('/my-api/auth/send', ['to' => '+233241112222'])->assertOk()->assertJsonPath('by', 'sms');
    expect($inbox)->toHaveCount(1)->and($inbox[0]['to'])->toBe('233241112222')->and($inbox[0]['text'])->toContain('sign-in code');

    $this->postJson('/my-api/auth/code', ['code' => codeIn($inbox[0]['text']) === '000000' ? '111111' : '000000'])->assertStatus(422);
    $this->postJson('/my-api/auth/code', ['code' => codeIn($inbox[0]['text'])])->assertOk()->assertJsonPath('step', 'signed_in');
    $this->getJson('/my-api/auth/me')->assertOk()->assertJsonPath('first_name', 'Ama')->assertJsonPath('has_password', false);

    // The account was made at the first sign-in; the audit names the member by number, never by name.
    $account = MemberAccount::query()->where('member_id', $ama->id)->sole();
    $row = DB::table('audit_events')->where('action', 'member.signed_in')->sole();
    expect($row->actor_name)->toBe('Member '.$ama->reference())->and($row->actor_name)->not->toContain('Ama')
        ->and($account->last_signed_in_at)->not->toBeNull();

    // A member is not staff: the back office stays shut.
    nextRequest();
    $this->getJson('/api/church')->assertUnauthorized();
    // A code works once.
    $this->postJson('/my-api/auth/sign-out')->assertOk();
    $this->postJson('/my-api/auth/code', ['code' => codeIn($inbox[0]['text'])])->assertStatus(422);
});

it('answers the same for a number not on the register, and sends nothing', function () {
    [, , $add] = memberAppChurch();
    $add('Ama', '0241112222');
    $inbox = smsInbox();

    $known = $this->postJson('/my-api/auth/send', ['to' => '0241112222'])->json('message');
    $unknown = $this->postJson('/my-api/auth/send', ['to' => '0249998888'])->json('message');
    expect($unknown)->toBe($known)->and($inbox)->toHaveCount(1);
});

it('lets a family sharing one phone choose who is signing in, among their own records only', function () {
    [, , $add] = memberAppChurch();
    $kofi = $add('Kofi', '0243334444');
    $efua = $add('Efua', '024 333 4444');
    $other = $add('Yaw', '0245556666');
    $inbox = smsInbox();

    $this->postJson('/my-api/auth/send', ['to' => '0243334444'])->assertOk();
    $people = $this->postJson('/my-api/auth/code', ['code' => codeIn($inbox[0]['text'])])->assertOk()->assertJsonPath('step', 'choose')->json('people');
    expect(array_column($people, 'name'))->toBe(['Kofi M.', 'Efua M.']);

    $this->postJson('/my-api/auth/choose', ['member_id' => $other->id])->assertStatus(422);
    $this->postJson('/my-api/auth/choose', ['member_id' => $efua->id])->assertOk()->assertJsonPath('step', 'signed_in');
    $this->getJson('/my-api/auth/me')->assertJsonPath('first_name', 'Efua');
    expect(MemberAccount::query()->where('member_id', $kofi->id)->exists())->toBeFalse();
});

it('spends a code after five wrong tries', function () {
    [, , $add] = memberAppChurch();
    $add('Ama', '0241112222');
    $inbox = smsInbox();
    $this->postJson('/my-api/auth/send', ['to' => '0241112222'])->assertOk();
    $right = codeIn($inbox[0]['text']);
    $wrong = $right === '123456' ? '654321' : '123456';
    foreach (range(1, 5) as $_) {
        $this->postJson('/my-api/auth/code', ['code' => $wrong])->assertStatus(422);
    }
    $this->postJson('/my-api/auth/code', ['code' => $right])->assertStatus(422);
});

it('signs a member in with a link by e-mail, once', function () {
    [, , $add] = memberAppChurch();
    $add('Abena', null, 'Abena@Example.test');
    Mail::fake();

    $this->postJson('/my-api/auth/send', ['to' => 'abena@example.test'])->assertOk()->assertJsonPath('by', 'email');
    $token = null;
    Mail::assertSent(MemberSignInLink::class, function (MemberSignInLink $mail) use (&$token) {
        parse_str((string) parse_url($mail->link, PHP_URL_QUERY), $q);
        $token = $q['token'];

        return $mail->hasTo('abena@example.test') && str_contains($mail->link, '/my/sign-in/link?token=');
    });
    $this->postJson('/my-api/auth/link', ['token' => $token])->assertOk()->assertJsonPath('step', 'signed_in');
    $this->postJson('/my-api/auth/sign-out')->assertOk();
    $this->postJson('/my-api/auth/link', ['token' => $token])->assertStatus(422);

    // An address not on the register: the same answer, no e-mail.
    $this->postJson('/my-api/auth/send', ['to' => 'nobody@example.test'])->assertOk();
    Mail::assertSentCount(1);
});

it('lets a member choose a password right after signing in, then sign in with it', function () {
    [, , $add] = memberAppChurch();
    $add('Ama', '0241112222');
    $inbox = smsInbox();
    $this->postJson('/my-api/auth/send', ['to' => '0241112222']);
    $this->postJson('/my-api/auth/code', ['code' => codeIn($inbox[0]['text'])])->assertOk();

    $this->putJson('/my-api/account/password', ['password' => 'short', 'password_confirmation' => 'short'])->assertStatus(422);
    $this->putJson('/my-api/account/password', ['password' => 'Grace-and-peace-7', 'password_confirmation' => 'Grace-and-peace-7'])->assertOk();
    // Changing it later needs the current one.
    $this->putJson('/my-api/account/password', ['password' => 'Another-one-2026', 'password_confirmation' => 'Another-one-2026'])->assertStatus(422);
    $this->postJson('/my-api/auth/sign-out')->assertOk();

    $this->postJson('/my-api/auth/password', ['to' => '024 111 2222', 'password' => 'wrong-password-1'])->assertStatus(422);
    $this->postJson('/my-api/auth/password', ['to' => '024 111 2222', 'password' => 'Grace-and-peace-7'])->assertOk()->assertJsonPath('step', 'signed_in');
    $this->getJson('/my-api/auth/me')->assertJsonPath('has_password', true);
    expect(DB::table('audit_events')->where('action', 'member_account.password_set')->count())->toBe(1);
});

it('keeps closed records out, and signs out a member whose record is closed', function () {
    [, , $add] = memberAppChurch();
    $ama = $add('Ama', '0241112222');
    $gone = $add('Kwame', '0247778888');
    DB::table('members')->where('id', $gone->id)->update(['status' => 'moved_away']);
    $inbox = smsInbox();

    $this->postJson('/my-api/auth/send', ['to' => '0247778888'])->assertOk();
    expect($inbox)->toHaveCount(0);

    $this->postJson('/my-api/auth/send', ['to' => '0241112222']);
    $this->postJson('/my-api/auth/code', ['code' => codeIn($inbox[0]['text'])])->assertOk();
    DB::table('members')->where('id', $ama->id)->update(['status' => 'left']);
    nextRequest();
    $this->getJson('/my-api/auth/me')->assertUnauthorized();
    nextRequest();
    $this->getJson('/my-api/auth/me')->assertUnauthorized();
});

it('says so when the church has no SMS yet, and refuses a passkey it does not know', function () {
    [, , $add] = memberAppChurch(sms: false);
    $add('Ama', '0241112222');
    $this->postJson('/my-api/auth/send', ['to' => '0241112222'])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'does not send codes by SMS'));

    $this->getJson('/my-api/auth/passkey/options')->assertOk()->assertJsonStructure(['challenge']);
    $this->postJson('/my-api/auth/passkey', ['start_authentication_response' => json_encode(['id' => 'x', 'rawId' => 'eA', 'type' => 'public-key',
        'response' => ['clientDataJSON' => 'e30', 'authenticatorData' => 'AA', 'signature' => 'AA']])])->assertStatus(422);
    $this->getJson('/my-api/account/passkeys')->assertUnauthorized();
});
