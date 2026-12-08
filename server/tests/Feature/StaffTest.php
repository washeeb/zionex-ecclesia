<?php

use App\Domain\Church\ChurchStructure;
use App\Domain\Staff\StaffException;
use App\Domain\Staff\StaffService;
use App\Models\RoleAssignment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use ZionEX\Platform\Licensing\LicenseException;

// Staff and roles (part 1b). Deny by default; a role covers its place and what is under it; nobody gives more than
// they have; only an owner makes owners; the last owner stays.

/** Head office > Northern area > Tamale district > two assemblies. */
function tree($church, $actor): array
{
    $s = app(ChurchStructure::class);
    $area = $s->add($actor, $church->headOffice(), 'area', 'Northern Area');
    $district = $s->add($actor, $area, 'district', 'Tamale District');

    return [$area, $district, $s->add($actor, $district, 'assembly', 'Lamashegu Assembly'), $s->add($actor, $area, 'assembly', 'Bolgatanga Assembly')];
}

it('makes the first owner once, with the church\'s roles, and refuses a weak password', function () {
    [$church] = installed();
    $staff = app(StaffService::class);

    expect(fn () => $staff->firstOwner($church, 'Owner', 'owner@example.test', 'short'))->toThrow(StaffException::class, 'at least 12');
    expect(fn () => $staff->firstOwner($church, 'Owner', 'owner@example.test', 'alllowercaseletters'))->toThrow(StaffException::class, 'at least 12');

    $owner = $staff->firstOwner($church, 'Owner', ' Owner@Example.TEST ', 'Owner-password-1');
    expect($owner->email)->toBe('owner@example.test')
        ->and($owner->mustUseTwoStep())->toBeTrue()
        ->and($owner->hasPermission('licence.manage'))->toBeTrue()
        ->and(DB::table('roles')->where('church_id', $church->id)->pluck('key')->sort()->values()->all())
        ->toBe(['administrator', 'it_admin', 'owner', 'pastor', 'secretary'])
        ->and(DB::table('audit_events')->where('action', 'staff.created')->value('changes'))->not->toContain('Owner-password-1');
    expect(fn () => $staff->firstOwner($church, 'Second', 'two@example.test', 'Owner-password-2'))->toThrow(StaffException::class, 'already has staff');
});

it('lets a role act at its place and below, never above, beside or church-wide', function () {
    [$church, $owner] = withOwner();
    [$area, $district, $lamashegu, $bolga] = tree($church, $owner->actor());
    $pastor = app(StaffService::class)->add($owner, 'District Pastor', 'pastor@example.test', 'Pastor-password-1', 'pastor', $district);

    expect($pastor->hasPermission('structure.view', $district))->toBeTrue()
        ->and($pastor->hasPermission('structure.view', $lamashegu))->toBeTrue()
        ->and($pastor->hasPermission('structure.view', $bolga))->toBeFalse()   // beside: same area, other assembly
        ->and($pastor->hasPermission('structure.view', $area))->toBeFalse()    // above
        ->and($pastor->hasPermission('structure.view'))->toBeFalse()           // no place given = church-wide
        ->and($pastor->hasPermission('structure.manage', $district))->toBeFalse(); // not in the role
});

it('gives IT administrators staff and licence only, no church data', function () {
    [$church, $owner] = withOwner();
    $it = app(StaffService::class)->add($owner, 'IT', 'it@example.test', 'It-password-123', 'it_admin', $church->headOffice());

    expect($it->hasPermission('staff.manage'))->toBeTrue()
        ->and($it->hasPermission('licence.manage'))->toBeTrue()
        ->and($it->hasPermission('structure.view'))->toBeFalse()
        ->and($it->hasPermission('audit.view'))->toBeFalse()
        ->and($it->mustUseTwoStep())->toBeTrue();
    // Nor can they hand themselves (or anyone) a role with church data.
    expect(fn () => app(StaffService::class)->add($it, 'X', 'x@example.test', 'X-password-1234', 'secretary', $church->headOffice()))
        ->toThrow(StaffException::class, 'may not give');
});

it('never lets anyone give more than they have, and only owners make owners', function () {
    [$church, $owner] = withOwner();
    [$area, $district] = tree($church, $owner->actor());
    $staff = app(StaffService::class);
    $admin = $staff->add($owner, 'Area Admin', 'admin@example.test', 'Admin-password-1', 'administrator', $area);

    $sec = $staff->add($admin, 'Secretary', 'sec@example.test', 'Sec-password-123', 'secretary', $district);
    expect($sec->hasPermission('structure.view', $district))->toBeTrue();
    expect(fn () => $staff->give($admin, $sec, 'secretary', $church->headOffice()))->toThrow(StaffException::class, 'may not give'); // above them
    expect(fn () => $staff->give($admin, $sec, 'it_admin', $area))->toThrow(StaffException::class, 'may not give');   // licence.manage they lack
    expect(fn () => $staff->give($admin, $sec, 'owner', $district))->toThrow(StaffException::class, 'may not give');
    expect(fn () => $staff->give($sec, $sec, 'administrator', $district))->toThrow(StaffException::class, 'may not give');

    $staff->give($owner, $admin, 'owner', $church->headOffice());
    expect($admin->fresh()->hasPermission('licence.manage'))->toBeTrue();
});

it('keeps the last owner, and nobody closes their own account', function () {
    [$church, $owner] = withOwner();
    $staff = app(StaffService::class);
    $only = RoleAssignment::query()->where('user_id', $owner->id)->firstOrFail();

    expect(fn () => $staff->takeAway($owner, $only))->toThrow(StaffException::class, 'last owner');
    expect(fn () => $staff->close($owner, $owner, 'Leaving'))->toThrow(StaffException::class, 'your own account');

    $second = $staff->add($owner, 'Second Owner', 'second@example.test', 'Second-password-1', 'owner', $church->headOffice());
    $staff->takeAway($second, $only);
    expect($owner->fresh()->hasPermission('staff.view'))->toBeFalse()
        ->and(DB::table('audit_events')->where('action', 'staff.role_taken')->count())->toBe(1);

    $staff->close($second, $owner->fresh(), 'Moved church');
    expect($owner->fresh()->is_active)->toBeFalse()
        ->and(User::query()->whereKey($owner->id)->exists())->toBeTrue(); // closed, never deleted
});

it('keeps to the licence\'s staff limit and refuses a second account for one e-mail address', function () {
    [$church, $owner] = withOwner(['limits' => ['branches' => null, 'devices' => null, 'users' => 2]]);
    $staff = app(StaffService::class);
    $staff->add($owner, 'Second', 'second@example.test', 'Second-password-1', 'secretary', $church->headOffice());

    expect(fn () => $staff->add($owner, 'Third', 'third@example.test', 'Third-password-1', 'secretary', $church->headOffice()))
        ->toThrow(LicenseException::class);
    expect(fn () => $staff->add($owner, 'Dup', 'SECOND@example.test', 'Dup-password-123', 'secretary', $church->headOffice()))
        ->toThrow(StaffException::class, 'already has an account');
});

it('makes the first owner from the command line, asking for the password twice', function () {
    installed();

    $this->artisan('ecclesia:owner', ['email' => 'owner@example.test', 'name' => 'Rev. Owner'])
        ->expectsQuestion('Choose a password (at least 12 characters, letters with numbers or symbols)', 'Owner-password-1')
        ->expectsQuestion('Type it again', 'Owner-password-2')
        ->expectsOutputToContain('not the same')->assertFailed();
    $this->artisan('ecclesia:owner', ['email' => 'owner@example.test', 'name' => 'Rev. Owner'])
        ->expectsQuestion('Choose a password (at least 12 characters, letters with numbers or symbols)', 'Owner-password-1')
        ->expectsQuestion('Type it again', 'Owner-password-1')
        ->expectsOutputToContain('is the owner')->assertSuccessful();
    expect(User::query()->where('email', 'owner@example.test')->first()->hasPermission('staff.manage'))->toBeTrue();
});
