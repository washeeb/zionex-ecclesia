<?php

use App\Domain\Church\ChurchStructure;
use App\Domain\Giving\Finance;
use App\Domain\Giving\Giving;
use App\Domain\Licensing\Licence;
use App\Domain\Members\Members;
use App\Domain\Messages\Messaging;
use App\Domain\Staff\StaffService;
use App\Models\Church;
use App\Models\FinanceCategory;
use App\Models\GivingFund;
use App\Models\JourneyStage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;
use ZionEX\Platform\Audit\Actor;
use ZionEX\Platform\Identity\CodeSender;
use ZionEX\Platform\Identity\TwoStepUser;
use ZionEX\Platform\Licensing\LicenseKey;
use ZionEX\Platform\Licensing\MachineFingerprint;

pest()->extend(TestCase::class)->use(RefreshDatabase::class)->in('Feature');

/** A development signing key for this test run: its public half is trusted, as in a development build. */
function devKeys(): string
{
    static $pair = null;
    $pair ??= sodium_crypto_sign_keypair();
    config(['zoe.license.dev_public_key' => base64_encode(sodium_crypto_sign_publickey($pair))]);

    return sodium_crypto_sign_secretkey($pair);
}

/** Sign a licence key for this installation (a Zoe key unless $more says otherwise). */
function licenceKey(array $more = []): string
{
    $payload = $more + ['v' => 1, 'kid' => 'dev', 'license_id' => (string) Str::uuid7(), 'customer' => 'Test Church', 'installation_id' => Licence::installationId(),
        'fingerprint' => MachineFingerprint::get(), 'issued_at' => now()->toIso8601String(), 'expires_at' => now()->addYear()->toDateString(), 'grace_days' => 14,
        'checkin_days' => 0, 'server_url' => null, 'limits' => ['branches' => null, 'devices' => null, 'users' => null], 'features' => null, 'modules' => null,
        'product' => 'zoe', 'dev' => true];

    return LicenseKey::issue($payload, devKeys());
}

/** Set up a church and activate a licence; returns [church, actor]. */
function installed(array $licence = []): array
{
    $church = app(ChurchStructure::class)->install('Grace Chapel International');
    $actor = Actor::system($church->id, 'Test', 'cli');
    app(Licence::class)->activate($actor, licenceKey($licence));

    return [Church::query()->firstOrFail(), $actor];
}

/** A church with a licence and its first super admin; returns [church, super admin]. */
function withOwner(array $licence = []): array
{
    [$church] = installed($licence);
    $owner = app(StaffService::class)->firstSuperAdmin($church, 'Rev. Owner', 'owner@example.test', 'Owner-password-1');

    return [$church, $owner];
}

// Shared by the members and attendance tests.

/** Head office > Tamale district > Lamashegu assembly; Bolgatanga assembly beside it under head office. */
function churchWithAssemblies(array $licence = []): array
{
    [$church, $owner] = withOwner($licence);
    $s = app(ChurchStructure::class);
    $district = $s->add($owner->actor(), $church->headOffice(), 'district', 'Tamale District');
    $lamashegu = $s->add($owner->actor(), $district, 'assembly', 'Lamashegu Assembly');
    $bolga = $s->add($owner->actor(), $church->headOffice(), 'assembly', 'Bolgatanga Assembly');

    return [$church, $owner, $district, $lamashegu, $bolga];
}

/** A church licensed for giving, with the usual funds and a member at Lamashegu. */
function givingChurch(array $features = ['giving']): array
{
    [$church, $owner, $district, $lamashegu, $bolga] = churchWithAssemblies(['features' => $features]);
    $giving = app(Giving::class);
    $giving->addUsualFunds($owner);
    $fund = fn (string $name) => GivingFund::query()->where('name', $name)->firstOrFail();
    $ama = app(Members::class)->add($owner, $lamashegu, ['first_name' => 'Ama', 'last_name' => 'Mensah'], stage('member'));

    return compact('church', 'owner', 'district', 'lamashegu', 'bolga', 'giving', 'fund', 'ama');
}

/** givingChurch() with the usual cash book categories and a cash box and a bank at Lamashegu. */
function financeChurch(array $features = ['giving']): array
{
    $g = givingChurch($features);
    $finance = app(Finance::class);
    $finance->addUsualCategories($g['owner']);
    $cat = fn (string $name) => FinanceCategory::query()->where('name', $name)->firstOrFail();
    $cash = $finance->saveAccount($g['owner'], null, $g['lamashegu'], ['name' => 'Cash box', 'kind' => 'cash']);
    $bank = $finance->saveAccount($g['owner'], null, $g['lamashegu'], ['name' => 'GCB current', 'kind' => 'bank', 'provider' => 'GCB', 'number_end' => '00123456']);

    return $g + compact('finance', 'cat', 'cash', 'bank');
}

function stage(string $key): JourneyStage
{
    return JourneyStage::query()->where('key', $key)->firstOrFail();
}

function staffWith(User $owner, string $role, $at, string $email): User
{
    return app(StaffService::class)->add($owner, ucfirst(strtok($email, '@')), $email, 'Staff-password-1', $role, $at);
}

/** Codes "sent" by message in a test, newest last. */
final class FakeCodeSender implements CodeSender
{
    public array $sent = [];

    public function send(TwoStepUser $user, #[SensitiveParameter] string $code, int $minutes): ?string
    {
        $this->sent[] = $code;

        return 'e-mail o…@example.test';
    }
}

// The member app (part 11).

/** A church licensed for the member app, with SMS set up and members at Lamashegu. Returns [owner, lamashegu, add(name, phone, email, household)]. */
function memberAppChurch(array $features = ['member_app'], bool $sms = true): array
{
    [, $owner, , $lamashegu] = churchWithAssemblies(['features' => $features]);
    if ($sms) {
        app(Messaging::class)->saveSettings($owner, ['sms_provider' => 'arkesel', 'sms_sender' => 'Grace', 'keys' => ['api_key' => 'ark-key-1234'],
            'country_code' => '233', 'audience_rule' => 'not_refused']);
    }
    $add = fn (string $first, ?string $phone = null, ?string $email = null, ?array $household = null) => app(Members::class)->add($owner, $lamashegu,
        ['first_name' => $first, 'last_name' => 'Mensah', 'phone' => $phone, 'email' => $email], stage('member'), $household);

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
