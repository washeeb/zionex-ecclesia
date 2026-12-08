<?php

use App\Domain\Staff\StaffService;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use ZionEX\Platform\Identity\AuthenticatorApp;
use ZionEX\Platform\Identity\CodeSender;

// Staff sign-in (part 1b): password, then the second step when the person has one. A role that needs a second step
// lets its holder in only to set one up. Every outcome is audited; passwords and codes never are.

function secretary($church, $owner): User
{
    return app(StaffService::class)->add($owner, 'Secretary', 'sec@example.test', 'Sec-password-123', 'secretary', $church->headOffice());
}

it('signs in with a password when the role needs no second step', function () {
    [$church, $owner] = withOwner();
    secretary($church, $owner);

    $this->postJson('/auth/sign-in', ['email' => 'SEC@example.test', 'password' => 'Sec-password-123'])->assertOk()->assertJson(['step' => 'signed_in']);
    $this->getJson('/auth/me')->assertOk()->assertJson(['email' => 'sec@example.test', 'must_set_up_two_step' => false, 'roles' => [['role' => 'secretary']]]);
    $this->postJson('/auth/sign-out')->assertOk();
    $this->getJson('/auth/me')->assertUnauthorized();

    $actions = DB::table('audit_events')->pluck('action')->all();
    expect($actions)->toContain('auth.signed_in', 'auth.signed_out')
        ->and(DB::table('audit_events')->pluck('changes')->implode(' '))->not->toContain('Sec-password-123');
});

it('refuses a wrong password, a closed account, and too many tries', function () {
    [$church, $owner] = withOwner();
    $sec = secretary($church, $owner);

    $this->postJson('/auth/sign-in', ['email' => 'sec@example.test', 'password' => 'wrong-password-1'])->assertUnprocessable();
    expect(DB::table('audit_events')->where('action', 'auth.sign_in_failed')->count())->toBe(1);

    app(StaffService::class)->close($owner, $sec, 'Left');
    $this->postJson('/auth/sign-in', ['email' => 'sec@example.test', 'password' => 'Sec-password-123'])->assertUnprocessable();

    foreach (range(1, 3) as $i) {
        $this->postJson('/auth/sign-in', ['email' => 'sec@example.test', 'password' => 'wrong-password-1']);
    }
    $this->postJson('/auth/sign-in', ['email' => 'sec@example.test', 'password' => 'Sec-password-123'])->assertStatus(429);
});

it('lets an owner with no second step in only to set one up, then asks for the app code next time', function () {
    withOwner();
    $app = app(AuthenticatorApp::class);

    $this->postJson('/auth/sign-in', ['email' => 'owner@example.test', 'password' => 'Owner-password-1'])->assertOk()->assertJson(['step' => 'set_up_two_step']);
    $this->getJson('/auth/passkeys')->assertForbidden()->assertJson(['must_set_up_two_step' => true]);
    $this->getJson('/auth/me')->assertOk()->assertJson(['must_set_up_two_step' => true]);

    $secret = $this->postJson('/auth/two-step/app/start')->assertOk()->json('secret');
    $this->postJson('/auth/two-step/app/confirm', ['code' => '000000'])->assertUnprocessable();
    $codes = $this->postJson('/auth/two-step/app/confirm', ['code' => $app->currentCode($secret)])->assertOk()->json('recovery_codes');
    expect($codes)->toHaveCount(AuthenticatorApp::RECOVERY_CODES);
    $this->getJson('/auth/passkeys')->assertOk();
    expect(DB::table('audit_events')->where('action', 'auth.two_step_on')->value('changes'))->not->toContain($secret);

    // Next sign-in: password, then the app (each code works once), or a recovery code.
    $this->postJson('/auth/sign-out');
    $this->postJson('/auth/sign-in', ['email' => 'owner@example.test', 'password' => 'Owner-password-1'])->assertOk()
        ->assertJson(['step' => 'two_step', 'method' => 'app']);
    $this->getJson('/auth/me')->assertUnauthorized();
    $this->postJson('/auth/two-step', ['method' => 'app', 'code' => '123456'])->assertUnprocessable();
    $this->postJson('/auth/two-step', ['method' => 'recovery', 'code' => $codes[0]])->assertOk()->assertJson(['step' => 'signed_in']);
    expect(DB::table('audit_events')->where('action', 'auth.signed_in_recovery_code')->count())->toBe(1);

    $this->postJson('/auth/sign-out');
    $this->postJson('/auth/sign-in', ['email' => 'owner@example.test', 'password' => 'Owner-password-1']);
    $this->postJson('/auth/two-step', ['method' => 'recovery', 'code' => $codes[0]])->assertUnprocessable(); // used up
});

it('stops guessing the second step after five wrong codes', function () {
    [, $owner] = withOwner();
    $app = app(AuthenticatorApp::class);
    $owner->saveAppAuthenticationSecret($secret = $app->generateSecret());

    $this->postJson('/auth/sign-in', ['email' => 'owner@example.test', 'password' => 'Owner-password-1']);
    foreach (range(1, 5) as $i) {
        $this->postJson('/auth/two-step', ['method' => 'app', 'code' => '000000'])->assertUnprocessable();
    }
    $this->postJson('/auth/two-step', ['method' => 'app', 'code' => $app->currentCode($secret)])->assertStatus(429);
});

it('sends a code by message to someone set to "password and a code"', function () {
    [$church, $owner] = withOwner();
    $sender = new FakeCodeSender;
    $this->app->instance(CodeSender::class, $sender);
    $sec = secretary($church, $owner);
    app(StaffService::class)->setSignInMethod($owner, $sec, 'code');

    $this->postJson('/auth/sign-in', ['email' => 'sec@example.test', 'password' => 'Sec-password-123'])->assertOk()
        ->assertJson(['step' => 'two_step', 'method' => 'signin_code']);
    expect($sender->sent)->toHaveCount(1);
    $this->postJson('/auth/two-step', ['method' => 'app', 'code' => '123456'])->assertUnprocessable(); // has no app
    $this->postJson('/auth/two-step/resend')->assertOk()->assertJson(['sent_to' => 'e-mail o…@example.test']);
    $this->postJson('/auth/two-step', ['method' => 'signin_code', 'code' => end($sender->sent)])->assertOk()->assertJson(['step' => 'signed_in']);
    expect(DB::table('audit_events')->pluck('changes')->implode(' '))->not->toContain(end($sender->sent));
});

it('refuses passkey sign-in without a challenge, and does not let a signed-out person add one', function () {
    withOwner();

    $this->getJson('/auth/passkey/options')->assertOk()->assertJsonStructure(['challenge']);
    $this->postJson('/auth/passkey', ['start_authentication_response' => '{"id":"x"}'])->assertUnprocessable();
    $this->getJson('/auth/passkeys/options')->assertUnauthorized();
});

it('lets a signed-in person ask for passkey options that make the device check them', function () {
    [, $owner] = withOwner();

    $options = $this->actingAs($owner)->getJson('/auth/passkeys/options')->assertOk()->json();
    expect($options['authenticatorSelection'])->toMatchArray(['userVerification' => 'required', 'residentKey' => 'required']);
    $this->actingAs($owner)->postJson('/auth/passkeys', ['name' => 'My phone', 'passkey' => '{"id":"not-real"}'])->assertUnprocessable();
    expect(DB::table('passkeys')->count())->toBe(0);
});
