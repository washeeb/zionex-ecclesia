<?php

namespace App\Http\Controllers\Api;

use App\Domain\Church\Departments;
use App\Domain\Groups\Groups;
use App\Models\ChurchGroup;
use App\Models\Department;
use App\Security\Authorizer;
use App\Security\Scope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Departments (church-wide) and groups (at assemblies). Groups are listed only where the person may see them. */
final class DepartmentController
{
    use Concerns;

    public function index(Request $request, Authorizer $authz): JsonResponse
    {
        $me = $this->me($request);
        abort_unless($authz->holdsAnywhere($me, 'departments.view') || $authz->holdsAnywhere($me, 'groups.view'), 403, 'You may not see departments.');

        return response()->json([
            'departments' => Department::query()->where('church_id', $me->church_id)->orderBy('name')->get(['id', 'name', 'code', 'is_active']),
            'suggested' => Departments::SUGGESTED,
            'can_manage' => $authz->allows($me, 'departments.manage'),
        ]);
    }

    public function store(Request $request, Departments $departments): JsonResponse
    {
        $data = $request->validate(['name' => 'required|string|max:100', 'code' => 'nullable|string|max:20|alpha_dash']);

        return response()->json($departments->add($this->me($request), $data['name'], $data['code'] ?? null), 201);
    }

    public function update(Request $request, Departments $departments, string $id): JsonResponse
    {
        $data = $request->validate(['name' => 'required|string|max:100']);

        return response()->json($departments->renameDepartment($this->me($request), $this->department($request, $id), $data['name']));
    }

    public function close(Request $request, Departments $departments, string $id): JsonResponse
    {
        $data = $request->validate(['reason' => 'required|string|max:255']);

        return response()->json($departments->closeDepartment($this->me($request), $this->department($request, $id), $data['reason']));
    }

    public function groups(Request $request, Authorizer $authz): JsonResponse
    {
        $me = $this->me($request);
        $request->validate(['unit_id' => 'nullable|uuid', 'department_id' => 'nullable|uuid']);
        $groups = ChurchGroup::query()->where('church_id', $me->church_id)->with('unit', 'department:id,name')
            ->when($request->query('unit_id'), fn ($q, $v) => $q->where('unit_id', $v))
            ->when($request->query('department_id'), fn ($q, $v) => $q->where('department_id', $v))->orderBy('name')->get();

        return response()->json($groups->filter(fn ($g) => $authz->allows($me, 'groups.view', Scope::group($g)))->values()->map(fn (ChurchGroup $g) => [
            'id' => $g->id, 'name' => $g->name, 'kind' => $g->kind, 'is_active' => $g->is_active, 'unit' => $g->unit->only('id', 'name'),
            'department' => $g->department?->only('id', 'name'), 'can_manage' => $authz->allows($me, 'groups.manage', Scope::group($g)),
            'members' => $g->memberships()->whereNull('left_on')->count(), 'can_open' => app(Groups::class)->mayView($me, $g),
        ]));
    }

    public function storeGroup(Request $request, Departments $departments): JsonResponse
    {
        $data = $request->validate(['unit_id' => 'required|uuid', 'department_id' => 'nullable|uuid', 'name' => 'required|string|max:100',
            'kind' => 'required|in:'.implode(',', array_keys(ChurchGroup::KINDS))]);
        $department = isset($data['department_id']) ? $this->department($request, $data['department_id']) : null;

        return response()->json($departments->addGroup($this->me($request), $this->unit($request, $data['unit_id']), $data['name'], $department, $data['kind']), 201);
    }

    public function updateGroup(Request $request, Departments $departments, string $id): JsonResponse
    {
        $data = $request->validate(['name' => 'required|string|max:100']);

        return response()->json($departments->renameGroup($this->me($request), $this->group($request, $id), $data['name']));
    }

    public function closeGroup(Request $request, Departments $departments, string $id): JsonResponse
    {
        $data = $request->validate(['reason' => 'required|string|max:255']);

        return response()->json($departments->closeGroup($this->me($request), $this->group($request, $id), $data['reason']));
    }

    private function department(Request $request, string $id): Department
    {
        return Department::query()->where('church_id', $this->me($request)->church_id)->findOrFail($id);
    }

    private function group(Request $request, string $id): ChurchGroup
    {
        return ChurchGroup::query()->where('church_id', $this->me($request)->church_id)->findOrFail($id);
    }
}
