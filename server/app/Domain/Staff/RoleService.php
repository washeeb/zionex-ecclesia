<?php

namespace App\Domain\Staff;

use App\Models\Role;
use App\Models\User;
use App\Security\Authorizer;
use App\Security\RoleCatalog;
use Illuminate\Support\Str;
use ZionEX\Platform\Audit\Recorder;

/**
 * The church's own roles (owner decision 2026-12-08: free, in the base). A role holds only permissions its maker holds
 * church-wide, never "everything"; it asks for a second step when its permissions are sensitive. Starting roles can
 * be renamed (denominations use different titles) but keep their permissions. Roles close, never delete.
 */
final class RoleService
{
    public function __construct(private readonly Recorder $recorder, private readonly Authorizer $authz) {}

    public function create(User $by, string $name, array $permissions, string $scope = 'place'): Role
    {
        $this->mayManage($by);
        $permissions = $this->checked($by, $permissions);
        if (! isset(RoleCatalog::SCOPES[$scope])) {
            throw new StaffException('Choose where the role is held: a place, one department, or one group.');
        }
        $name = $this->name($by, $name);
        $key = Str::limit(Str::slug($name, '_'), 30, '');
        $n = 1;
        for ($base = $key ?: 'role'; Role::query()->where('church_id', $by->church_id)->where('key', $key)->exists(); $key = $base.'_'.(++$n));

        return $this->recorder->save($by->actor(), new Role(['church_id' => $by->church_id, 'key' => $key, 'name' => $name, 'permissions' => $permissions,
            'scope' => $scope, 'rank' => 0, 'two_step_required' => RoleCatalog::needsTwoStep($permissions), 'is_system' => false]), 'role.created');
    }

    /** Rename any role you could give; change the permissions of the church's own roles. */
    public function update(User $by, Role $role, ?string $name = null, ?array $permissions = null): Role
    {
        $this->mayManage($by);
        if ($role->church_id !== $by->church_id || $role->key === 'support' || ($role->isTop() && $this->authz->rank($by) < $role->rank)) {
            throw new StaffException("You may not change the role {$role->name}.");
        }
        if ($name !== null) {
            $role->name = $this->name($by, $name, $role->id);
        }
        if ($permissions !== null) {
            if ($role->is_system) {
                throw new StaffException("{$role->name} is a starting role: its permissions stay as they are. Make a new role instead.");
            }
            $this->checked($by, $role->permissions); // nobody narrows or widens a role holding what they do not hold themselves
            $role->permissions = $this->checked($by, $permissions);
            $role->two_step_required = RoleCatalog::needsTwoStep($role->permissions);
        }

        return $this->recorder->save($by->actor(), $role, 'role.changed');
    }

    /** Close one of the church's own roles once nobody holds it. */
    public function close(User $by, Role $role): Role
    {
        $this->mayManage($by);
        if ($role->church_id !== $by->church_id || $role->is_system) {
            throw new StaffException('Starting roles stay; rename them if you need to.');
        }
        if ($role->newQuery()->getConnection()->table('role_assignments')->where('role_id', $role->id)->exists()) {
            throw new StaffException("Someone still holds {$role->name}. Take it away from them first.");
        }
        $role->is_active = false;

        return $this->recorder->save($by->actor(), $role, 'role.closed');
    }

    private function mayManage(User $by): void
    {
        if (! $this->authz->allows($by, 'roles.manage')) {
            throw new StaffException('You may not make or change roles.');
        }
    }

    /** @return list<string> */
    private function checked(User $by, array $permissions): array
    {
        $permissions = array_values(array_unique($permissions));
        if ($permissions === []) {
            throw new StaffException('Choose at least one permission.');
        }
        foreach ($permissions as $p) {
            if (! isset(RoleCatalog::PERMISSIONS[$p])) {
                throw new StaffException("There is no permission \"{$p}\".");
            }
            if (! Authorizer::licensed($p)) {
                throw new StaffException(RoleCatalog::PERMISSIONS[$p][0].' is part of a paid option this licence does not include.');
            }
            if (! $this->authz->allows($by, $p)) {
                throw new StaffException('You may only give a role permissions you hold for the whole church: '.RoleCatalog::PERMISSIONS[$p][0].'.');
            }
        }
        sort($permissions);

        return $permissions;
    }

    private function name(User $by, string $name, ?string $except = null): string
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 60) {
            throw new StaffException('Give the role a name of up to 60 characters.');
        }
        if (Role::query()->where('church_id', $by->church_id)->whereRaw('lower(name) = ?', [mb_strtolower($name)])->when($except, fn ($q) => $q->whereKeyNot($except))->exists()) {
            throw new StaffException("There is already a role called {$name}.");
        }

        return $name;
    }
}
