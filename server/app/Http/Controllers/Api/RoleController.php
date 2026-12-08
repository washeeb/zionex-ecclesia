<?php

namespace App\Http\Controllers\Api;

use App\Domain\Staff\RoleService;
use App\Models\Role;
use App\Security\Authorizer;
use App\Security\RoleCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Roles and the permission catalogue (only permissions whose screens are built are offered). */
final class RoleController
{
    use Concerns;

    public function index(Request $request, Authorizer $authz): JsonResponse
    {
        $me = $this->me($request);
        abort_unless($authz->holdsAnywhere($me, 'staff.view') || $authz->holdsAnywhere($me, 'roles.manage'), 403, 'You may not see roles.');
        $built = RoleCatalog::built();

        return response()->json([
            'roles' => Role::query()->where('church_id', $me->church_id)->where('key', '!=', 'support')->orderByDesc('rank')->orderBy('name')->get()
                ->map(fn (Role $r) => $r->only(['id', 'key', 'name', 'scope', 'rank', 'two_step_required', 'is_system', 'is_active'])
                    + ['permissions' => $r->permissions === ['*'] ? ['*'] : array_values(array_filter($r->permissions, fn ($p) => isset($built[$p]))),
                        'later_permissions' => $r->permissions === ['*'] ? 0 : count(array_diff($r->permissions, array_keys($built)))]),
            'permissions' => collect($built)->map(fn ($p, $key) => ['key' => $key, 'label' => $p[0], 'area' => strstr($key, '.', true),
                'sensitive' => RoleCatalog::needsTwoStep([$key])])->values(),
            'scopes' => RoleCatalog::SCOPES,
            'can_manage' => $authz->allows($me, 'roles.manage'),
        ]);
    }

    public function store(Request $request, RoleService $roles): JsonResponse
    {
        $data = $request->validate(['name' => 'required|string|max:60', 'permissions' => 'required|array|min:1', 'permissions.*' => 'string',
            'scope' => 'required|in:'.implode(',', array_keys(RoleCatalog::SCOPES))]);

        return response()->json($roles->create($this->me($request), $data['name'], $data['permissions'], $data['scope']), 201);
    }

    public function update(Request $request, RoleService $roles, string $id): JsonResponse
    {
        $data = $request->validate(['name' => 'sometimes|required|string|max:60', 'permissions' => 'sometimes|required|array|min:1', 'permissions.*' => 'string']);

        return response()->json($roles->update($this->me($request), $this->role($request, $id), $data['name'] ?? null, $data['permissions'] ?? null));
    }

    public function close(Request $request, RoleService $roles, string $id): JsonResponse
    {
        return response()->json($roles->close($this->me($request), $this->role($request, $id)));
    }

    private function role(Request $request, string $id): Role
    {
        return Role::query()->where('church_id', $this->me($request)->church_id)->findOrFail($id);
    }
}
