<?php

use App\Domain\Church\ChurchStructure;
use App\Domain\Church\StructureException;
use App\Domain\Licensing\Licence;
use App\Models\Church;
use App\Models\ChurchUnit;
use Illuminate\Support\Facades\DB;
use ZionEX\Platform\Audit\Actor;
use ZionEX\Platform\Audit\AuditVerifier;
use ZionEX\Platform\Licensing\LicenseException;

// The church structure (owner decision 2026-12-08: denomination-ready): head office, then optional areas and
// districts, then assemblies. Every change goes through the recorder, so it is audited and the licence can stop it.

it('sets up the church with its head office and an installation id, once', function () {
    $church = app(ChurchStructure::class)->install('Grace Chapel International', 'ghs');

    expect($church->currency)->toBe('GHS')
        ->and($church->headOffice()->only('level', 'name', 'code'))->toBe(['level' => 'head_office', 'name' => 'Head office', 'code' => 'HQ'])
        ->and(Licence::installationId())->toMatch('/^[0-9a-f-]{36}$/')
        ->and(DB::table('audit_events')->orderBy('seq')->pluck('action')->all())->toBe(['church.created', 'church_unit.created', ...array_fill(0, 6, 'journey_stage.created')])
        ->and(DB::table('outbox_events')->count())->toBe(8);
    expect(fn () => app(ChurchStructure::class)->install('Another'))->toThrow(StructureException::class, 'already has a church');
});

it('changes nothing until a licence is activated', function () {
    $church = app(ChurchStructure::class)->install('Grace Chapel International');
    $actor = Actor::system($church->id, 'Test', 'cli');

    expect(app(Licence::class)->status()['state'])->toBe('unlicensed')
        ->and(fn () => app(ChurchStructure::class)->add($actor, $church->headOffice(), 'assembly', 'Adenta Assembly'))
        ->toThrow(LicenseException::class, 'not activated');
});

it('builds a denomination: areas, districts and assemblies, each under a higher level', function () {
    [$church, $actor] = installed();
    $s = app(ChurchStructure::class);
    $hq = $church->headOffice();

    $area = $s->add($actor, $hq, 'area', 'Greater Accra Area');
    $district = $s->add($actor, $area, 'district', 'Adenta District');
    $adenta = $s->add($actor, $district, 'assembly', 'Adenta Assembly');
    $single = $s->add($actor, $hq, 'assembly', 'Central Assembly', 'cen');

    expect([$area->code, $district->code, $adenta->code, $single->code])->toBe(['GREATERACCRA', 'ADENTA', 'ADENTA2', 'CEN'])
        ->and($adenta->parent->is($district))->toBeTrue();
    expect(fn () => $s->add($actor, $adenta, 'district', 'Wrong'))->toThrow(StructureException::class, 'A district cannot sit under an assembly.')
        ->and(fn () => $s->add($actor, $district, 'area', 'Wrong'))->toThrow(StructureException::class, 'An area cannot sit under a district.')
        ->and(fn () => $s->add($actor, $hq, 'head_office', 'Second'))->toThrow(StructureException::class, 'Choose an area')
        ->and(fn () => $s->add($actor, $hq, 'assembly', 'Copy', 'CEN'))->toThrow(StructureException::class, 'CEN is already used');
});

it('closes a place only after the places under it, never head office, and keeps the audit chain whole', function () {
    [$church, $actor] = installed();
    $s = app(ChurchStructure::class);
    $district = $s->add($actor, $church->headOffice(), 'district', 'Tema District');
    $assembly = $s->add($actor, $district, 'assembly', 'Community 1 Assembly');

    expect(fn () => $s->close($actor, $district, 'merged'))->toThrow(StructureException::class, 'Close or move the places under Tema District first.')
        ->and(fn () => $s->close($actor, $church->headOffice(), 'x'))->toThrow(StructureException::class, 'Head office cannot be closed.');
    $s->close($actor, $assembly, 'Merged with Community 2');
    $s->close($actor, $district, 'Merged');
    expect(fn () => $s->add($actor, $district->fresh(), 'assembly', 'New'))->toThrow(StructureException::class, 'Tema District is closed.')
        ->and(fn () => $s->reopen($actor, $assembly->fresh()))->toThrow(StructureException::class, 'Reopen Tema District first.');

    $s->rename($actor, $district->fresh(), 'Tema East District');
    expect(DB::table('audit_events')->where('action', 'church_unit.closed')->orderBy('seq')->value('reason'))->toBe('Merged with Community 2')
        ->and(ChurchUnit::query()->count())->toBe(3) // closed, never deleted
        ->and(app(AuditVerifier::class)->verify($church->id)['ok'])->toBeTrue();
});

it('counts open assemblies against the licence', function () {
    [$church, $actor] = installed(['limits' => ['branches' => 2, 'devices' => null, 'users' => null]]);
    $s = app(ChurchStructure::class);
    $one = $s->add($actor, $church->headOffice(), 'assembly', 'One');
    $s->add($actor, $church->headOffice(), 'assembly', 'Two');

    expect(fn () => $s->add($actor, $church->headOffice(), 'assembly', 'Three'))->toThrow(LicenseException::class, 'Your licence allows 2 assemblies')
        ->and($s->add($actor, $church->headOffice(), 'district', 'Districts do not count')->level)->toBe('district');
    $s->close($actor, $one, 'Merged');
    expect($s->add($actor, $church->headOffice(), 'assembly', 'Three')->code)->toBe('THREE');
});
