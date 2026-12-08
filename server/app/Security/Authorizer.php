<?php

namespace App\Security;

use App\Models\ChurchUnit;
use App\Models\Role;
use App\Models\RoleAssignment;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Who may do what, where. Deny by default:
 *   - a closed account, or a closed role, gives nothing;
 *   - a permission comes only from a role the person holds;
 *   - a role held at a place covers that place and everything under it, never above or beside it;
 *   - a role held for a department covers only that department (there and below); one held for a group, only that
 *     group; a role held at a place for neither covers everything there;
 *   - with no place given, the action is church-wide and needs the role at head office ("missing scope is not global
 *     scope": a district role never becomes church-wide by leaving the place out, nor a department role by leaving
 *     the department out).
 */
final class Authorizer
{
    public function allows(User $user, string $permission, ChurchUnit|Scope|null $at = null): bool
    {
        if (! $user->is_active) {
            return false;
        }
        $scope = $this->scope($user, $at);

        return $scope !== null && $this->covering($user, $scope)->contains(fn (RoleAssignment $a) => self::grants($a->role, $permission));
    }

    public static function grants(Role $role, string $permission): bool
    {
        return $role->is_active && (in_array('*', $role->permissions, true) || in_array($permission, $role->permissions, true));
    }

    /** The highest top-role rank the person holds over this place (0 if none). Top roles are held church-wide. */
    public function rank(User $user, ChurchUnit|Scope|null $at = null): int
    {
        $scope = $this->scope($user, $at);

        return $scope && $user->is_active ? (int) $this->covering($user, $scope)->filter(fn ($a) => $a->role->is_active && $a->department_id === null
            && $a->group_id === null)->max(fn ($a) => $a->role->rank) : 0;
    }

    /**
     * Whether $user may give (or take away) $role at $at: they must manage staff there and hold every permission of
     * the role there. A top role needs the same rank or higher. The SyncLytics support role is never given in the app.
     */
    public function mayGrant(User $user, Role $role, ChurchUnit|Scope $at): bool
    {
        if ($role->key === 'support' || ! $this->allows($user, 'staff.manage', $at)) {
            return false;
        }
        if ($role->isTop() || in_array('*', $role->permissions, true)) {
            return $this->rank($user, $at) >= max($role->rank, 1);
        }

        return collect($role->permissions)->every(fn (string $p) => $this->allows($user, $p, $at));
    }

    /** The place and every place above it, up to head office. @return list<string> */
    public function lineage(ChurchUnit $unit): array
    {
        $ids = [];
        for ($u = $unit; $u !== null && ! in_array($u->id, $ids, true); $u = $u->parent) {
            $ids[] = $u->id;
        }

        return $ids;
    }

    private function scope(User $user, ChurchUnit|Scope|null $at): ?Scope
    {
        if ($at instanceof Scope) {
            return $at->unit->church_id === $user->church_id ? $at : null;
        }
        $unit = $at ?? ChurchUnit::query()->where('church_id', $user->church_id)->where('level', 'head_office')->first();

        return $unit && $unit->church_id === $user->church_id ? Scope::place($unit) : null;
    }

    /** The person's role assignments that reach this scope. @return Collection<int, RoleAssignment> */
    private function covering(User $user, Scope $scope): Collection
    {
        return $user->roleAssignments()->whereIn('unit_id', $this->lineage($scope->unit))->with('role')->get()
            ->filter(fn (RoleAssignment $a) => $a->role !== null && match (true) {
                $a->group_id !== null => $a->group_id === $scope->groupId,
                $a->department_id !== null => $a->department_id === $scope->departmentId,
                default => true,
            });
    }
}
