<?php

use App\Domain\Church\ChurchStructure;
use App\Domain\Church\Departments;
use App\Domain\Church\StructureException;
use App\Domain\Staff\RoleService;
use App\Domain\Staff\StaffException;
use App\Domain\Staff\StaffService;
use App\Models\Role;
use App\Security\Scope;

// Departments, groups and the church's own roles (owner decisions 2026-12-08: departments run at any place, groups
// meet at an assembly; department heads see only their department, group leaders only their group; custom roles free).

/** Head office > Tamale district > Lamashegu and Kalpohin assemblies; Youth and Music departments. */
function churchWithDepartments(array $licence = ['features' => ['giving']]): array
{
    [$church, $super] = withOwner($licence);
    $s = app(ChurchStructure::class);
    $district = $s->add($super->actor(), $church->headOffice(), 'district', 'Tamale District');
    $lamashegu = $s->add($super->actor(), $district, 'assembly', 'Lamashegu Assembly');
    $kalpohin = $s->add($super->actor(), $district, 'assembly', 'Kalpohin Assembly');
    $d = app(Departments::class);

    return [$church, $super, $district, $lamashegu, $kalpohin, $d->add($super, 'Youth'), $d->add($super, 'Music')];
}

it('keeps a department head to their department, there and below', function () {
    [$church, $super, $district, $lamashegu, $kalpohin, $youth, $music] = churchWithDepartments();
    $head = app(StaffService::class)->add($super, 'Youth Head', 'youth@example.test', 'Youth-password-1', 'department_head', Scope::department($district, $youth));

    expect($head->hasPermission('members.view', Scope::department($lamashegu, $youth)))->toBeTrue()
        ->and($head->hasPermission('members.view', Scope::department($lamashegu, $music)))->toBeFalse() // another department
        ->and($head->hasPermission('members.view', $lamashegu))->toBeFalse()                         // the whole assembly
        ->and($head->hasPermission('members.view', Scope::department($church->headOffice(), $youth)))->toBeFalse() // above
        ->and($head->mustUseTwoStep())->toBeTrue();

    expect(fn () => app(StaffService::class)->add($super, 'X', 'x@example.test', 'X-password-1234', 'department_head', $district))
        ->toThrow(StaffException::class, 'choose the department');
});

it('lets a department head run their groups and appoint group leaders, who see only their group', function () {
    [, $super, $district, $lamashegu, $kalpohin, $youth, $music] = churchWithDepartments();
    $staff = app(StaffService::class);
    $d = app(Departments::class);
    $head = $staff->add($super, 'Youth Head', 'youth@example.test', 'Youth-password-1', 'department_head', Scope::department($district, $youth));

    $fellowship = $d->addGroup($head, $lamashegu, 'Lamashegu Youth Fellowship', $youth, 'fellowship');
    expect(fn () => $d->addGroup($head, $lamashegu, 'Choir', $music, 'choir'))->toThrow(StructureException::class, 'may not');
    expect(fn () => $d->addGroup($head, $district, 'District Youth', $youth))->toThrow(StructureException::class, 'assembly');
    $other = $d->addGroup($super, $kalpohin, 'Kalpohin Youth Fellowship', $youth, 'fellowship');

    $leader = $staff->add($head, 'Leader', 'leader@example.test', 'Leader-password-1', 'group_leader', Scope::group($fellowship));
    expect($leader->hasPermission('attendance.record', Scope::group($fellowship)))->toBeTrue()
        ->and($leader->hasPermission('attendance.record', Scope::group($other)))->toBeFalse()
        ->and($leader->hasPermission('attendance.record', Scope::department($lamashegu, $youth)))->toBeFalse()
        ->and($leader->mustUseTwoStep())->toBeFalse();
    expect(fn () => $staff->add($head, 'Clerk', 'clerk@example.test', 'Clerk-password-1', 'data_clerk', $lamashegu))
        ->toThrow(StaffException::class, 'may not give');

    $d->closeGroup($head, $fellowship, 'Merged');
    expect(fn () => $staff->give($head, $leader, 'group_leader', Scope::group($fellowship->fresh())))->toThrow(StaffException::class, 'closed');
    expect(fn () => $d->closeDepartment($super, $youth, 'Merged'))->toThrow(StructureException::class, 'open groups');
});

it('keeps department names and codes unique, and only lets church-wide managers add them', function () {
    [, $super, $district, , , $youth] = churchWithDepartments();
    $d = app(Departments::class);
    $pastor = app(StaffService::class)->add($super, 'Pastor', 'p@example.test', 'Pastor-password-1', 'district_pastor', $district);

    expect($youth->code)->toBe('YOUTH')
        ->and(fn () => $d->add($super, 'youth'))->toThrow(StructureException::class, 'already a department')
        ->and(fn () => $d->add($pastor, 'Ushers'))->toThrow(StructureException::class, 'may not');
});

it('lets a church make its own roles from permissions its maker holds church-wide', function () {
    [$church, $super, $district] = churchWithDepartments();
    $roles = app(RoleService::class);
    $staff = app(StaffService::class);

    $role = $roles->create($super, 'Protocol officer', ['members.view', 'events.checkin', 'events.view']);
    expect($role->key)->toBe('protocol_officer')->and($role->two_step_required)->toBeFalse();
    $p = $staff->add($super, 'Protocol', 'protocol@example.test', 'Protocol-password1', 'protocol_officer', $district);
    expect($p->hasPermission('events.checkin', $district))->toBeTrue();

    $treasurer = $roles->create($super, 'District treasurer', ['giving.view', 'giving.record']);
    expect($treasurer->two_step_required)->toBeTrue();
    expect(fn () => $roles->create($super, 'Everything', ['*']))->toThrow(StaffException::class, 'no permission');
    expect(fn () => $roles->create($super, 'Protocol Officer', ['members.view']))->toThrow(StaffException::class, 'already a role');

    $admin = $staff->add($super, 'Admin', 'admin@example.test', 'Admin-password-1', 'administrator', $church->headOffice());
    expect(fn () => $roles->create($admin, 'Money', ['finance.view']))->toThrow(StaffException::class, 'permissions you hold');
    expect(fn () => $roles->update($admin, $treasurer, permissions: ['members.view']))->toThrow(StaffException::class, 'permissions you hold');

    $pastorRole = Role::query()->where('key', 'presiding_elder')->first();
    expect($roles->update($admin, $pastorRole, name: 'Assembly leader')->name)->toBe('Assembly leader');
    expect(fn () => $roles->update($admin, $pastorRole, permissions: ['members.view']))->toThrow(StaffException::class, 'starting role');
    expect(fn () => $roles->update($admin, Role::query()->where('key', 'super_admin')->first(), name: 'Boss'))
        ->toThrow(StaffException::class, 'may not change');

    expect(fn () => $roles->close($super, $role))->toThrow(StaffException::class, 'still holds');
    $roles->close($super, $treasurer);
    expect(fn () => $staff->add($super, 'T', 't@example.test', 'Treasurer-pass1', 'district_treasurer', $district))->toThrow(StaffException::class, 'closed');
});
