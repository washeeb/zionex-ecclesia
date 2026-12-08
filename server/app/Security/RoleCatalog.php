<?php

namespace App\Security;

use App\Models\Church;
use App\Models\Role;
use ZionEX\Platform\Audit\Actor;
use ZionEX\Platform\Audit\Recorder;

/**
 * The permissions Ecclesia knows and the roles every church starts with. Deny by default: a person can do only what
 * one of their roles names, at the place the role is held (and below). Later parts add their own permissions.
 *
 * IT administrators look after staff accounts and the licence; they get no church data (members, pastoral care,
 * giving) unless they are also given a role that has it.
 */
final class RoleCatalog
{
    public const PERMISSIONS = [
        'structure.view' => 'See the church structure',
        'structure.manage' => 'Add, rename and close areas, districts and assemblies',
        'staff.view' => 'See staff and their roles',
        'staff.manage' => 'Add staff, give and take away roles, close accounts',
        'licence.manage' => 'See and enter the licence',
        'audit.view' => 'See the audit trail',
    ];

    /** key => [name, permissions ('*' = all), second step required] */
    public const ROLES = [
        'owner' => ['Owner', ['*'], true],
        'administrator' => ['Church administrator', ['structure.view', 'structure.manage', 'staff.view', 'staff.manage', 'audit.view'], true],
        'it_admin' => ['IT administrator', ['staff.view', 'staff.manage', 'licence.manage'], true],
        'pastor' => ['Pastor', ['structure.view', 'staff.view'], false],
        'secretary' => ['Secretary', ['structure.view'], false],
    ];

    /** Add any missing system roles to the church (never changes one that exists). */
    public static function seed(Actor $actor, Church $church): void
    {
        foreach (self::ROLES as $key => [$name, $permissions, $twoStep]) {
            if (! Role::query()->where('church_id', $church->id)->where('key', $key)->exists()) {
                app(Recorder::class)->save($actor, new Role(['church_id' => $church->id, 'key' => $key, 'name' => $name, 'permissions' => $permissions,
                    'two_step_required' => $twoStep, 'is_system' => true]), 'role.created');
            }
        }
    }
}
