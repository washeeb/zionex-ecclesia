<?php

namespace App\Http\Controllers\Api;

use App\Domain\Church\ChurchStructure;
use App\Models\ChurchUnit;
use App\Security\Authorizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The church structure. Each person sees the places they hold structure.view over (and the places above them, by
 * name only, so the tree makes sense); changes need structure.manage at the place above the one changed.
 */
final class StructureController
{
    use Concerns;

    public function index(Request $request, Authorizer $authz): JsonResponse
    {
        $me = $this->me($request);
        $visible = array_flip($authz->reach($me, 'structure.view'));
        $manage = array_flip($authz->reach($me, 'structure.manage'));
        // Department heads and group leaders see the places their department or group meets at, to add and find groups.
        $groupPlaces = array_flip($authz->reach($me, 'groups.view', scoped: true));
        $units = ChurchUnit::query()->where('church_id', $me->church_id)->orderBy('name')->get();
        $byId = $units->keyBy('id');
        $shown = [];
        foreach (array_keys($visible + $groupPlaces) as $id) {
            for ($u = $byId[$id] ?? null; $u && ! isset($shown[$u->id]); $u = $u->parent_id ? ($byId[$u->parent_id] ?? null) : null) {
                $shown[$u->id] = true;
            }
        }

        return response()->json($units->filter(fn ($u) => isset($shown[$u->id]))->values()->map(fn (ChurchUnit $u) => [
            'id' => $u->id, 'parent_id' => $u->parent_id, 'level' => $u->level, 'name' => $u->name, 'code' => $u->code, 'is_active' => $u->is_active,
            'can_view' => isset($visible[$u->id]), 'can_add_under' => isset($manage[$u->id]) && $u->is_active,
            'can_change' => $u->parent_id !== null && isset($manage[$u->parent_id]),
        ]));
    }

    public function store(Request $request, ChurchStructure $structure): JsonResponse
    {
        $data = $request->validate(['parent_id' => 'required|uuid', 'level' => 'required|in:area,district,assembly', 'name' => 'required|string|max:150',
            'code' => 'nullable|string|max:20|alpha_dash']);
        $parent = $this->unit($request, $data['parent_id']);
        $this->must($request, 'structure.manage', $parent);

        return response()->json($structure->add($this->me($request)->actor(), $parent, $data['level'], $data['name'], $data['code'] ?? null), 201);
    }

    public function update(Request $request, ChurchStructure $structure, string $id): JsonResponse
    {
        $data = $request->validate(['name' => 'required|string|max:150']);
        $unit = $this->changeable($request, $id);

        return response()->json($structure->rename($this->me($request)->actor(), $unit, $data['name']));
    }

    public function close(Request $request, ChurchStructure $structure, string $id): JsonResponse
    {
        $data = $request->validate(['reason' => 'required|string|max:255']);

        return response()->json($structure->close($this->me($request)->actor(), $this->changeable($request, $id), $data['reason']));
    }

    public function reopen(Request $request, ChurchStructure $structure, string $id): JsonResponse
    {
        return response()->json($structure->reopen($this->me($request)->actor(), $this->changeable($request, $id)));
    }

    private function changeable(Request $request, string $id): ChurchUnit
    {
        $unit = $this->unit($request, $id);
        abort_if($unit->parent === null, 422, 'Head office is renamed under the church\'s details and never closes.');
        $this->must($request, 'structure.manage', $unit->parent);

        return $unit;
    }
}
