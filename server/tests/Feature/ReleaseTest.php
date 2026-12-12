<?php

use App\Domain\Licensing\CheckIn;
use App\Domain\Licensing\Licence;
use App\Domain\Licensing\ReleaseManifest;
use App\Domain\Licensing\Watermark;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use ZionEX\Platform\Licensing\Signer;

// Part 12a: the signed, stamped release build; a changed copy goes view-only; the daily check-in, with the newest version
// (owner 2026-12-12: an "update available" notice besides the signed release ZIP).

beforeEach(function () {
    $pair = sodium_crypto_sign_keypair();
    $this->prod = ['kid' => 'syn-test', 'secret' => sodium_crypto_sign_secretkey($pair)];
    config(['zoe.license.public_keys' => ['syn-test' => base64_encode(sodium_crypto_sign_publickey($pair))]]);
    $this->manifest = base_path(ReleaseManifest::PATH);
});

afterEach(function () {
    @unlink($this->manifest);
    ReleaseManifest::forget();
    Licence::forget();
});

/** Pretend this copy is a release: a manifest signed with the test production key (optionally with one hash wrong). */
function asRelease(array $prod, string $version = '1.0.0', ?string $wrong = null): void
{
    $m = ['build_id' => 'BTEST1234', 'version' => $version, 'product' => 'zoe', 'customer' => 'Test', 'kid' => $prod['kid'], 'files' => ReleaseManifest::hashes(base_path())];
    if ($wrong) {
        $m['files'][$wrong] = str_repeat('0', 64);
    }
    $m['sig'] = Signer::sign($m, $prod['secret']);
    file_put_contents(base_path(ReleaseManifest::PATH), json_encode($m));
    ReleaseManifest::forget();
    Licence::forget();
}

it('builds a copy for one church: committed code, stamped, with a signed manifest of the guarded files and its version', function () {
    $key = tempnam(sys_get_temp_dir(), 'zoekey');
    file_put_contents($key, json_encode(['kid' => 'syn-test', 'secret' => base64_encode($this->prod['secret'])]));
    $out = sys_get_temp_dir().DIRECTORY_SEPARATOR.'zoerel'.bin2hex(random_bytes(4));
    try {
        $this->artisan('release:build', ['--customer' => 'Grace Chapel', '--release' => '1.0.0', '--key' => $key, '--out' => $out, '--without-web' => true,
            '--without-libraries' => true])->expectsOutputToContain('Zoe 1.0.0, build B')->assertSuccessful();
        $log = json_decode(trim(file_get_contents("{$out}/builds.jsonl")), true);
        $root = "{$out}/{$log['build_id']}/server";
        $m = json_decode(file_get_contents("{$root}/".ReleaseManifest::PATH), true);
        $body = $m;
        unset($body['sig']);
        expect($m)->toMatchArray(['version' => '1.0.0', 'customer' => 'Grace Chapel', 'kid' => 'syn-test', 'product' => 'zoe'])
            ->and(Signer::verify($body, $m['sig'], sodium_crypto_sign_publickey_from_secretkey($this->prod['secret'])))->toBeTrue()
            ->and($m['files'])->toBe(ReleaseManifest::hashes($root))->toHaveKey('config/zoe.php')->toHaveKey('app/Domain/Licensing/Licence.php')
            ->and(Watermark::reveal(file_get_contents("{$root}/app/Domain/Licensing/Licence.php")))->toBe(["{$log['build_id']}|Grace Chapel"])
            ->and(is_dir("{$root}/tests"))->toBeFalse()
            ->and(is_file("{$out}/{$log['build_id']}/installer/ubuntu/install.sh"))->toBeTrue()
            ->and(is_file("{$out}/{$log['build_id']}/installer/docker/docker-compose.yml"))->toBeTrue()
            ->and(glob("{$out}/zionex-zoe-1.0.0-grace-chapel-{$log['build_id']}.zip"))->toHaveCount(1);

        // Refused before anything is built: no version, the development key, a key file that is not the listed key.
        $this->artisan('release:build', ['--customer' => 'X', '--key' => $key, '--out' => $out])->expectsOutputToContain('Give --customer and --release')->assertFailed();
        file_put_contents($key, json_encode(['kid' => 'dev', 'secret' => base64_encode($this->prod['secret'])]));
        $this->artisan('release:build', ['--customer' => 'X', '--release' => '1.0.0', '--key' => $key, '--out' => $out])->expectsOutputToContain('not a production key')->assertFailed();
        file_put_contents($key, json_encode(['kid' => 'syn-test', 'secret' => base64_encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair()))]));
        $this->artisan('release:build', ['--customer' => 'X', '--release' => '1.0.0', '--key' => $key, '--out' => $out])->expectsOutputToContain('does not match')->assertFailed();
        expect(count(file("{$out}/builds.jsonl")))->toBe(1);
    } finally {
        @unlink($key);
        File::deleteDirectory($out);
    }
});

it('goes view only when a guarded file of a release was changed, or the manifest is not signed by SyncLytics', function () {
    installed();
    asRelease($this->prod);
    expect(app(Licence::class)->status())->toMatchArray(['state' => 'active', 'read_only' => false])->and(ReleaseManifest::version())->toBe('1.0.0');

    asRelease($this->prod, '1.0.0', 'config/zoe.php');
    $s = app(Licence::class)->status();
    expect($s['read_only'])->toBeTrue()->and($s['message'])->toContain('config/zoe.php has been changed or removed');

    asRelease(['kid' => 'syn-test', 'secret' => sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())]);
    expect(app(Licence::class)->status()['message'])->toContain('not signed by SyncLytics');
});

it('checks in daily: keeps the answer, tells the licence manager of a newer version, takes a renewed key, and ignores an answer it cannot verify', function () {
    [, $owner] = withOwner(['server_url' => 'https://licence.test', 'checkin_days' => 30]);
    asRelease($this->prod);
    $renewed = null;
    $next = [[], null]; // what the fake licence server adds to its answer, and the key it signs with (null: SyncLytics')
    Http::fake(['licence.test/*' => function (HttpRequest $r) use (&$next, &$renewed) {
        $a = $next[0] + ['license_id' => $r['license_id'], 'status' => 'active', 'message' => null, 'license_key' => $renewed, 'nonce' => $r['nonce'],
            'server_time' => now()->toIso8601String()];

        return Http::response(['answer' => $a, 'kid' => 'syn-test', 'sig' => Signer::sign($a, $next[1] ?? $this->prod['secret'])]);
    }]);
    $answer = function (array $extra = [], ?string $secret = null) use (&$next) {
        $next = [$extra, $secret];
    };

    $answer(['latest' => ['version' => '1.2.0', 'released_on' => '2026-12-20', 'notes' => 'Faster pages']]);
    $this->artisan('licence:checkin')->expectsOutputToContain('Licence confirmed.')->assertSuccessful();
    Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://licence.test/api/license/checkin' && $r['product'] === 'zoe' && $r['version'] === '1.0.0'
        && $r['tampered'] === false && $r['build_id'] === 'BTEST1234');
    expect(DB::table('licenses')->where('is_current', true)->value('checkin_status'))->toBe('active')
        ->and(CheckIn::update())->toBe(['version' => '1.2.0', 'released_on' => '2026-12-20', 'notes' => 'Faster pages']);
    $this->actingAs($owner)->getJson('/api/licence')->assertJsonPath('version', '1.0.0')->assertJsonPath('update.version', '1.2.0');
    $this->actingAs($owner)->getJson('/api/portal')->assertJsonFragment(['label' => 'A new version of ZionEX Zoe is out: 1.2.0']);

    // Not signed by SyncLytics: nothing changes.
    $answer(['status' => 'revoked'], sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair()));
    $this->artisan('licence:checkin')->expectsOutputToContain('could not be verified');
    expect(app(Licence::class)->status()['read_only'])->toBeFalse();

    // A renewed key comes back with the answer and is entered.
    $renewed = licenceKey(['server_url' => 'https://licence.test', 'customer' => 'Grace Chapel (renewed)']);
    $answer();
    $this->artisan('licence:checkin')->assertSuccessful();
    expect(app(Licence::class)->status()['customer'])->toBe('Grace Chapel (renewed)')->and(CheckIn::update())->toBeNull();

    // Revoked: view only.
    $renewed = null;
    $answer(['status' => 'revoked', 'message' => 'This licence is being used on another installation.']);
    $this->artisan('licence:checkin')->assertSuccessful();
    expect(app(Licence::class)->status())->toMatchArray(['read_only' => true]);
});
