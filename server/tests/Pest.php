<?php

use App\Domain\Church\ChurchStructure;
use App\Domain\Licensing\Licence;
use App\Models\Church;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;
use ZionEX\Platform\Audit\Actor;
use ZionEX\Platform\Licensing\LicenseKey;
use ZionEX\Platform\Licensing\MachineFingerprint;

pest()->extend(TestCase::class)->use(RefreshDatabase::class)->in('Feature');

/** A development signing key for this test run: its public half is trusted, as in a development build. */
function devKeys(): string
{
    static $pair = null;
    $pair ??= sodium_crypto_sign_keypair();
    config(['ecclesia.license.dev_public_key' => base64_encode(sodium_crypto_sign_publickey($pair))]);

    return sodium_crypto_sign_secretkey($pair);
}

/** Sign a licence key for this installation (an Ecclesia key unless $more says otherwise). */
function licenceKey(array $more = []): string
{
    $payload = $more + ['v' => 1, 'kid' => 'dev', 'license_id' => (string) Str::uuid7(), 'customer' => 'Test Church', 'installation_id' => Licence::installationId(),
        'fingerprint' => MachineFingerprint::get(), 'issued_at' => now()->toIso8601String(), 'expires_at' => now()->addYear()->toDateString(), 'grace_days' => 14,
        'checkin_days' => 0, 'server_url' => null, 'limits' => ['branches' => null, 'devices' => null, 'users' => null], 'features' => null, 'modules' => null,
        'product' => 'ecclesia', 'dev' => true];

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
