<?php

namespace App\Domain\Inventory;

use App\Http\Controllers\Api\MemberController;
use App\Models\ChurchUnit;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Security\Authorizer;
use App\Security\Scope;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who reaches what in inventory (part 9), for property and supplies alike. inventory.view or inventory.manage at a
 * place covers it and the places under it; held for one department, only what is in that department's care.
 * Nothing at all unless the licence names `inventory`.
 */
final class Reach
{
    public function __construct(private readonly Authorizer $authz) {}

    /** Narrow a query of rows with unit_id and department_id to those the person reaches with this permission. */
    public function limit(Builder $q, User $me, string $permission, ?callable $also = null): Builder
    {
        if (! $me->is_active || ! Authorizer::licensed($permission)) {
            return $q->whereRaw('false');
        }
        $places = $this->authz->reach($me, $permission);
        $departments = $me->roleAssignments()->whereNotNull('department_id')->whereNull('group_id')->with('role')->get()
            ->filter(fn (RoleAssignment $a) => $a->role && Authorizer::grants($a->role, $permission));

        return $q->where(function ($w) use ($places, $departments, $also) {
            $w->whereIn('unit_id', $places);
            if ($also) {
                $also($w);
            }
            foreach ($departments as $a) {
                $unit = ChurchUnit::query()->find($a->unit_id);
                if ($unit) {
                    $w->orWhere(fn ($d) => $d->where('department_id', $a->department_id)->whereIn('unit_id', MemberController::placesUnder($unit)));
                }
            }
        });
    }

    /** The scope a row sits in: its whole place (never a trimmed copy), and its department if any. */
    public function scope(string $unitId, ?string $departmentId, ?ChurchUnit $loaded = null): Scope
    {
        $unit = $loaded?->church_id ? $loaded : ChurchUnit::query()->findOrFail($unitId);

        return $departmentId ? new Scope($unit, $departmentId) : Scope::place($unit);
    }

    /** Places, and departments there, where the person holds inventory.manage. @return list<array{unit: ChurchUnit, department_id: ?string}> */
    public function placesToAdd(User $me): array
    {
        if (! Authorizer::licensed('inventory.manage')) {
            return [];
        }
        $out = [];
        foreach ($me->roleAssignments()->whereNull('group_id')->with('role', 'unit')->get() as $a) {
            if (! $a->role || ! Authorizer::grants($a->role, 'inventory.manage') || ! $a->unit) {
                continue;
            }
            foreach (ChurchUnit::query()->whereIn('id', MemberController::placesUnder($a->unit))->where('is_active', true)->get() as $u) {
                $out[$u->id.'|'.$a->department_id] = ['unit' => $u, 'department_id' => $a->department_id];
            }
        }

        return array_values($out);
    }
}
