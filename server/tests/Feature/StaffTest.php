<?php

use App\Domain\Church\ChurchStructure;
use App\Domain\Staff\StaffException;
use App\Domain\Staff\StaffService;
use App\Models\Department;
use App\Models\Role;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Security\Authorizer;
use App\Security\RoleCatalog;
use App\Security\Scope;
use Illuminate\Support\Facades\DB;
use ZionEX\Platform\Licensing\LicenseException;

// Staff and roles (part 1b). Deny by default; a role covers its place and what is under it; nobody gives more than
// they have; top roles (support > super admin > owner) only from the same rank or higher; a leader always stays.

/** Head office > Northern area > Tamale district > Lamashegu assembly; Bolgatanga assembly straight under the area. */
function tree($church, $actor): array
{
    $s = app(ChurchStructure::class);
    $area = $s->add($actor, $church->headOffice(), 'area', 'Northern Area');
    $district = $s->add($actor, $area, 'district', 'Tamale District');

    return [$area, $district, $s->add($actor, $district, 'assembly', 'Lamashegu Assembly'), $s->add($actor, $area, 'assembly', 'Bolgatanga Assembly')];
}

it('makes the first super admin once, with the church\'s roles, and refuses a weak password', function () {
    [$church] = installed();
    $staff = app(StaffService::class);

    expect(fn () => $staff->firstSuperAdmin($church, 'Owner', 'owner@example.test', 'short'))->toThrow(StaffException::class, 'at least 12');
    expect(fn () => $staff->firstSuperAdmin($church, 'Owner', 'owner@example.test', 'alllowercaseletters'))->toThrow(StaffException::class, 'at least 12');

    $first = $staff->firstSuperAdmin($church, 'Owner', ' Owner@Example.TEST ', 'Owner-password-1');
    expect($first->email)->toBe('owner@example.test')
        ->and($first->mustUseTwoStep())->toBeTrue()
        ->and($first->hasPermission('licence.manage'))->toBeTrue()
        ->and(DB::table('roles')->where('church_id', $church->id)->pluck('key')->sort()->values()->all())
        ->toBe(collect(RoleCatalog::ROLES)->keys()->sort()->values()->all())
        ->and(DB::table('audit_events')->where('action', 'staff.created')->value('changes'))->not->toContain('Owner-password-1');
    expect(fn () => $staff->firstSuperAdmin($church, 'Second', 'two@example.test', 'Owner-password-2'))->toThrow(StaffException::class, 'already has staff');
});

it('asks for a second step for every role that touches staff, the licence, money, care or the audit trail', function () {
    $twoStep = collect(RoleCatalog::ROLES)->filter(fn ($r) => RoleCatalog::needsTwoStep($r[1]))->keys()->sort()->values()->all();

    expect($twoStep)->toBe(['administrator', 'area_head', 'auditor', 'care_officer', 'department_head', 'district_pastor', 'finance_approver', 'finance_officer',
        'it_admin', 'owner', 'pastor', 'super_admin', 'support'])
        ->and(collect(RoleCatalog::ROLES)->flatMap(fn ($r) => $r[1])->reject(fn ($p) => $p === '*')->diff(array_keys(RoleCatalog::PERMISSIONS))->all())->toBe([]);
});

it('lets a role act at its place and below, never above, beside or church-wide', function () {
    [$church, $owner] = withOwner();
    [$area, $district, $lamashegu, $bolga] = tree($church, $owner->actor());
    $pastor = app(StaffService::class)->add($owner, 'District Pastor', 'pastor@example.test', 'Pastor-password-1', 'district_pastor', $district);

    expect($pastor->hasPermission('members.view', $district))->toBeTrue()
        ->and($pastor->hasPermission('members.view', $lamashegu))->toBeTrue()
        ->and($pastor->hasPermission('members.view', $bolga))->toBeFalse()   // beside: same area, other assembly
        ->and($pastor->hasPermission('members.view', $area))->toBeFalse()    // above
        ->and($pastor->hasPermission('members.view'))->toBeFalse()           // no place given = church-wide
        ->and($pastor->hasPermission('structure.manage', $district))->toBeFalse(); // not in the role
});

it('gives IT administrators staff and licence only, no church data', function () {
    [$church, $owner] = withOwner();
    $it = app(StaffService::class)->add($owner, 'IT', 'it@example.test', 'It-password-123', 'it_admin', $church->headOffice());

    expect($it->hasPermission('staff.manage'))->toBeTrue()
        ->and($it->hasPermission('licence.manage'))->toBeTrue()
        ->and($it->hasPermission('structure.view'))->toBeFalse()
        ->and($it->hasPermission('members.view'))->toBeFalse()
        ->and($it->hasPermission('audit.view'))->toBeFalse()
        ->and($it->mustUseTwoStep())->toBeTrue();
    expect(fn () => app(StaffService::class)->add($it, 'X', 'x@example.test', 'X-password-1234', 'secretary', $church->headOffice()))
        ->toThrow(StaffException::class, 'may not give');
});

it('never lets anyone give more than they have', function () {
    [$church, $owner] = withOwner(['features' => ['giving']]); // so the finance officer's money permissions count
    [$area, $district] = tree($church, $owner->actor());
    $staff = app(StaffService::class);
    $admin = $staff->add($owner, 'Area Admin', 'admin@example.test', 'Admin-password-1', 'administrator', $area);

    $sec = $staff->add($admin, 'Secretary', 'sec@example.test', 'Sec-password-123', 'secretary', $district);
    expect($sec->hasPermission('members.manage', $district))->toBeTrue();
    expect(fn () => $staff->give($admin, $sec, 'secretary', $church->headOffice()))->toThrow(StaffException::class, 'may not give'); // above them
    expect(fn () => $staff->give($admin, $sec, 'it_admin', $area))->toThrow(StaffException::class, 'may not give');   // licence.manage they lack
    expect(fn () => $staff->give($admin, $sec, 'finance_officer', $area))->toThrow(StaffException::class, 'may not give'); // money they lack
    expect(fn () => $staff->give($admin, $sec, 'owner', $church->headOffice()))->toThrow(StaffException::class, 'may not give');
    expect(fn () => $staff->give($sec, $sec, 'administrator', $district))->toThrow(StaffException::class, 'may not give');
});

it('ranks the top roles: super admin over owner, owners make owners, nobody gives the support role', function () {
    [$church, $super] = withOwner();
    $staff = app(StaffService::class);
    $hq = $church->headOffice();
    [$area] = tree($church, $super->actor());
    $owner = $staff->add($super, 'Owner', 'o@example.test', 'Owner-password-2', 'owner', $hq);

    expect(fn () => $staff->give($super, $owner, 'owner', $area))->toThrow(StaffException::class, 'whole church');
    $owner2 = $staff->add($owner, 'Owner Two', 'o2@example.test', 'Owner-password-3', 'owner', $hq);
    expect(fn () => $staff->give($owner, $owner2, 'super_admin', $hq))->toThrow(StaffException::class, 'may not give');
    expect(fn () => $staff->close($owner, $super, 'Trying'))->toThrow(StaffException::class, 'may not give');
    expect(fn () => $staff->give($super, $owner, 'support', $hq))->toThrow(StaffException::class, 'may not give');

    $staff->give($super, $owner2, 'super_admin', $hq);
    $staff->close($super, $owner, 'Stepped down');
    expect($owner->fresh()->is_active)->toBeFalse();
});

it('keeps the last super admin or owner, and nobody closes their own account', function () {
    [$church, $super] = withOwner();
    $staff = app(StaffService::class);
    $only = RoleAssignment::query()->where('user_id', $super->id)->firstOrFail();

    expect(fn () => $staff->takeAway($super, $only))->toThrow(StaffException::class, 'last super admin or owner');
    expect(fn () => $staff->close($super, $super, 'Leaving'))->toThrow(StaffException::class, 'your own account');

    $second = $staff->add($super, 'Second', 'second@example.test', 'Second-password-1', 'super_admin', $church->headOffice());
    $staff->takeAway($second, $only);
    expect($super->fresh()->hasPermission('staff.view'))->toBeFalse()
        ->and(DB::table('audit_events')->where('action', 'staff.role_taken')->count())->toBe(1);

    $staff->close($second, $super->fresh(), 'Moved church');
    expect($super->fresh()->is_active)->toBeFalse()
        ->and(User::query()->whereKey($super->id)->exists())->toBeTrue(); // closed, never deleted
    $staff->reopen($second, $super->fresh());
    expect($super->fresh()->is_active)->toBeTrue();
});

it('keeps a SyncLytics support account above the super admin, which the church can switch off and on', function () {
    [$church, $super] = withOwner(['limits' => ['branches' => null, 'devices' => null, 'users' => 1]]);
    $staff = app(StaffService::class);
    $support = $staff->supportAccount($church, 'SyncLytics Support', 'support@example.test', 'Support-password-1');

    expect($support->hasPermission('licence.manage'))->toBeTrue()
        ->and($staff->isSupport($support))->toBeTrue()
        ->and(fn () => $staff->close($support, $super, 'Test'))->toThrow(StaffException::class, 'last super admin or owner');
    // The support account is not counted against the licence's staff limit (1 here, the super admin).
    expect(fn () => $staff->add($super, 'Extra', 'extra@example.test', 'Extra-password-1', 'secretary', $church->headOffice()))->toThrow(LicenseException::class);

    $staff->close($super, $support, 'Not needed now');
    expect($support->fresh()->is_active)->toBeFalse()
        ->and(DB::table('audit_events')->where('action', 'staff.support_switched_off')->count())->toBe(1);
    expect(fn () => $staff->supportAccount($church, 'SyncLytics Support', 'support@example.test', 'Support-password-2'))
        ->toThrow(StaffException::class, 'switched the support account off');
    $staff->reopen($super, $support->fresh());
    expect($support->fresh()->is_active)->toBeTrue();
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

it('makes the first super admin from the command line, asking for the password twice', function () {
    installed();

    $this->artisan('zoe:super-admin', ['email' => 'owner@example.test', 'name' => 'Rev. Owner'])
        ->expectsQuestion('Choose a password (at least 12 characters, letters with numbers or symbols)', 'Owner-password-1')
        ->expectsQuestion('Type it again', 'Owner-password-2')
        ->expectsOutputToContain('not the same')->assertFailed();
    $this->artisan('zoe:super-admin', ['email' => 'owner@example.test', 'name' => 'Rev. Owner'])
        ->expectsQuestion('Choose a password (at least 12 characters, letters with numbers or symbols)', 'Owner-password-1')
        ->expectsQuestion('Type it again', 'Owner-password-1')
        ->expectsOutputToContain('is the super admin')->assertSuccessful();
    expect(User::query()->where('email', 'owner@example.test')->first()->hasPermission('staff.manage'))->toBeTrue();
});

it('lets each leader appoint the roles that work under them', function () {
    [$church, $super] = withOwner();
    $authz = app(Authorizer::class);
    $staff = app(StaffService::class);
    $hq = $church->headOffice();
    $role = fn (string $key) => Role::query()->where('key', $key)->firstOrFail();
    $chain = [
        'administrator' => ['secretary', 'data_clerk', 'events_coordinator', 'communications_officer', 'presiding_elder', 'elder', 'deacon', 'department_head', 'group_leader'],
        'district_pastor' => ['pastor', 'presiding_elder', 'elder', 'deacon', 'secretary', 'data_clerk', 'department_head', 'group_leader'],
        'it_admin' => ['it_admin'],
    ];
    foreach ($chain as $leader => $appoints) {
        $u = $staff->add($super, $leader, "{$leader}@example.test", 'Leader-password-1', $leader, $hq);
        foreach ($appoints as $key) {
            $scope = match ($role($key)->scope) {
                'department' => Scope::department($hq, Department::query()->firstOrCreate(['church_id' => $church->id, 'code' => 'YOUTH'], ['name' => 'Youth'])),
                default => $hq,
            };
            if ($role($key)->scope !== 'group') {
                expect($authz->mayGrant($u, $role($key), $scope))->toBeTrue("{$leader} should appoint {$key}");
            }
        }
    }
    foreach (array_keys(RoleCatalog::ROLES) as $key) {
        expect($authz->mayGrant($super, $role($key), $hq))->toBe($key !== 'support', "super admin and {$key}");
    }
});
