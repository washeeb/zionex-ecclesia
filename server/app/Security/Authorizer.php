<?php

namespace App\Security;

use App\Models\ChurchUnit;
use App\Models\Role;
use App\Models\User;

/**
 * Who may do what, where. Deny by default:
 *   - a closed account may do nothing;
 *   - a permission comes only from a role the person holds;
 *   - a role held at a place covers that place and everything under it, never above or beside it;
 *   - with no place given, the action is church-wide and needs the role at head office ("missing scope is not global
 *     scope": a district role never becomes church-wide by leaving the place out).
 */
final class Authorizer
{
    public function allows(User $user, string $permission, ?ChurchUnit $at = null): bool
    {
        if (! $user->is_active) {
            return false;
        }
        $places = $at ? $this->lineage($at) : ChurchUnit::query()->where('church_id', $user->church_id)->where('level', 'head_office')->pluck('id')->all();
        if ($places === []) {
            return false;
        }

        return $user->roleAssignments()->whereIn('unit_id', $places)->with('role')->get()
            ->contains(fn ($a) => $a->role && self::grants($a->role, $permission));
    }

    public static function grants(Role $role, string $permission): bool
    {
        return in_array('*', $role->permissions, true) || in_array($permission, $role->permissions, true);
    }

    /** Whether $user may give $role at $at: they must hold every one of its permissions there; only an owner makes owners. */
    public function mayGrant(User $user, Role $role, ChurchUnit $at): bool
    {
        if (! $this->allows($user, 'staff.manage', $at)) {
            return false;
        }
        if (in_array('*', $role->permissions, true)) {
            return $user->roleAssignments()->whereIn('unit_id', $this->lineage($at))->whereHas('role', fn ($q) => $q->where('key', 'owner'))->exists();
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
}
