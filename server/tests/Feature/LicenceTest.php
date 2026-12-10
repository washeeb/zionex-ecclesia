<?php

use App\Domain\Church\ChurchStructure;
use App\Domain\Licensing\Licence;
use Illuminate\Support\Facades\DB;
use ZionEX\Platform\Audit\Actor;
use ZionEX\Platform\Licensing\LicenseException;

// Licences per product (owner decision 2026-12-06): a Zoe copy opens only a Zoe key, and paid extras
// (owner decision 2026-12-08: giving, projects, inventory, media, member app) only when the key names them.

beforeEach(function () {
    $this->church = app(ChurchStructure::class)->install('Grace Chapel International');
    $this->actor = Actor::system($this->church->id, 'Test', 'cli');
});

it('activates a Zoe key for this installation and audits it', function () {
    $p = app(Licence::class)->activate($this->actor, licenceKey(['customer' => 'Grace Chapel']));

    expect(app(Licence::class)->status())->toMatchArray(['state' => 'active', 'read_only' => false, 'customer' => 'Grace Chapel', 'product' => 'zoe'])
        ->and(DB::table('audit_events')->where('action', 'licence.activated')->value('subject_id'))->toBe(DB::table('licenses')->value('id'))
        ->and($p['customer'])->toBe('Grace Chapel');
});

it('refuses a ZionEX key, a key for another installation and a key it did not sign', function () {
    $l = app(Licence::class);
    expect(fn () => $l->activate($this->actor, licenceKey(['product' => 'zionex'])))->toThrow(LicenseException::class, 'This licence key is for ZionEX, not ZionEX Zoe.')
        ->and(fn () => $l->activate($this->actor, licenceKey(['product' => null])))->toThrow(LicenseException::class, 'is for ZionEX, not')
        ->and(fn () => $l->activate($this->actor, licenceKey(['installation_id' => 'another'])))->toThrow(LicenseException::class, 'for a different installation')
        ->and(fn () => $l->activate($this->actor, 'SYN1-abc.def'))->toThrow(LicenseException::class);
    expect(DB::table('licenses')->count())->toBe(0);
});

it('opens a paid extra only when the licence names it', function () {
    $l = app(Licence::class);
    $l->activate($this->actor, licenceKey(['features' => null]));
    expect($l->hasExtra('giving'))->toBeFalse('"all features" does not include paid extras');

    $l->activate($this->actor, licenceKey(['features' => ['giving', 'media']]));
    expect($l->hasExtra('giving'))->toBeTrue()->and($l->hasExtra('media'))->toBeTrue()->and($l->hasExtra('member_app'))->toBeFalse()
        ->and(DB::table('licenses')->where('is_current', true)->count())->toBe(1);
});

it('goes read-only after expiry and grace, and the recorder then refuses changes', function () {
    app(Licence::class)->activate($this->actor, licenceKey(['expires_at' => now()->subDays(20)->toDateString()]));
    $s = app(Licence::class)->status();

    expect($s['state'])->toBe('read_only')->and($s['message'])->toContain('grace period has ended')
        ->and(fn () => app(ChurchStructure::class)->add($this->actor, $this->church->headOffice(), 'assembly', 'X'))->toThrow(LicenseException::class, 'grace period has ended');
});

it('the install command sets up the church and prints the installation code', function () {
    DB::table('journey_stages')->delete();
    DB::table('church_units')->delete();
    DB::table('churches')->delete();
    $this->artisan('zoe:install', ['name' => 'Living Waters'])->expectsOutputToContain('Living Waters is set up')->expectsOutputToContain('SYNREQ-')->assertSuccessful();
    $this->artisan('licence:status')->expectsOutputToContain('State: unlicensed')->assertSuccessful();
});
