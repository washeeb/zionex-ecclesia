<?php

namespace App\Http\Controllers\Api;

use App\Domain\Staff\StaffService;
use App\Models\ChurchGroup;
use App\Models\Department;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Security\Authorizer;
use App\Security\Scope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use ZionEX\Platform\Identity\TwoStep;

/**
 * Staff and their roles. A person sees the staff who hold a role where they may see staff; the SyncLytics support
 * account is shown to the super admin and owners, who can switch it off and on.
 */
final class StaffController
{
    use Concerns;

    public function index(Request $request, Authorizer $authz, StaffService $staff): JsonResponse
    {
        $me = $this->me($request);
        $wide = $authz->allows($me, 'staff.view');
        $top = $authz->rank($me) >= 80;
        $users = User::query()->where('church_id', $me->church_id)->with('roleAssignments.role', 'roleAssignments.unit', 'roleAssignments.department',
            'roleAssignments.group')->orderBy('name')->get();

        $shown = $users->filter(function (User $u) use ($me, $authz, $staff, $wide, $top) {
            if ($staff->isSupport($u)) {
                return $top;
            }

            return $u->roleAssignments->isEmpty() ? $wide : $u->roleAssignments->contains(fn ($a) => $authz->allows($me, 'staff.view', $a->scope()));
        });
        abort_if($shown->isEmpty() && ! $authz->holdsAnywhere($me, 'staff.view'), 403, 'You may not see staff.');

        return response()->json($shown->values()->map(fn (User $u) => $this->present($request, $u)));
    }

    public function store(Request $request, StaffService $staff): JsonResponse
    {
        $data = $request->validate(['name' => 'required|string|max:150', 'email' => 'required|email|max:255', 'phone' => 'nullable|string|max:30',
            'password' => 'required|string|max:200', 'role' => 'required|string|max:40'] + $this->scopeRules());
        // The password is a starting one: the person chooses their own at the first sign-in.
        $user = $staff->add($this->me($request), $data['name'], $data['email'], $data['password'], $data['role'], $this->scope($request, $data),
            $data['phone'] ?? null, mustChangePassword: true);

        return response()->json($this->present($request, $user->fresh()), 201);
    }

    public function give(Request $request, StaffService $staff, string $id): JsonResponse
    {
        $data = $request->validate(['role' => 'required|string|max:40'] + $this->scopeRules());
        $user = $this->user($request, $id);
        $staff->give($this->me($request), $user, $data['role'], $this->scope($request, $data));

        return response()->json($this->present($request, $user->fresh()));
    }

    public function takeAway(Request $request, StaffService $staff, string $assignment): JsonResponse
    {
        $a = RoleAssignment::query()->whereHas('user', fn ($q) => $q->where('church_id', $this->me($request)->church_id))->findOrFail($assignment);
        $staff->takeAway($this->me($request), $a);

        return response()->json($this->present($request, $a->user->fresh()));
    }

    public function close(Request $request, StaffService $staff, string $id): JsonResponse
    {
        $data = $request->validate(['reason' => 'required|string|max:255']);

        return response()->json($this->present($request, $staff->close($this->me($request), $this->user($request, $id), $data['reason'])));
    }

    public function reopen(Request $request, StaffService $staff, string $id): JsonResponse
    {
        return response()->json($this->present($request, $staff->reopen($this->me($request), $this->user($request, $id))));
    }

    public function signInMethod(Request $request, StaffService $staff, string $id): JsonResponse
    {
        $data = $request->validate(['method' => 'required|in:password,code']);

        return response()->json($this->present($request, $staff->setSignInMethod($this->me($request), $this->user($request, $id), $data['method'])));
    }

    public function temporaryPassword(Request $request, StaffService $staff, string $id): JsonResponse
    {
        $data = $request->validate(['password' => 'required|string|max:200']);

        return response()->json($this->present($request, $staff->setTemporaryPassword($this->me($request), $this->user($request, $id), $data['password'])));
    }

    public function resetTwoStep(Request $request, StaffService $staff, string $id): JsonResponse
    {
        $data = $request->validate(['reason' => 'required|string|max:255']);

        return response()->json($this->present($request, $staff->resetTwoStep($this->me($request), $this->user($request, $id), $data['reason'])));
    }

    private function present(Request $request, User $u): array
    {
        $me = $this->me($request);
        $authz = app(Authorizer::class);
        $staff = app(StaffService::class);
        $u->loadMissing('roleAssignments.role', 'roleAssignments.unit', 'roleAssignments.department', 'roleAssignments.group');

        return [
            'id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'phone' => $u->phone, 'is_active' => $u->is_active,
            'is_support' => $staff->isSupport($u), 'signin_method' => $u->signin_method, 'must_change_password' => $u->must_change_password,
            'last_signed_in_at' => $u->last_signed_in_at, 'two_step' => array_keys(TwoStep::enabled($u)), 'passkeys' => $u->passkeys()->count(),
            'is_me' => $u->is($me),
            'roles' => $u->roleAssignments->map(fn (RoleAssignment $a) => [
                'id' => $a->id, 'role' => $a->role->key, 'name' => $a->role->name, 'unit' => $a->unit->only('id', 'name', 'level'),
                'department' => $a->department?->only('id', 'name'), 'group' => $a->group?->only('id', 'name'),
                'can_take_away' => $authz->mayGrant($me, $a->role, $a->scope()),
            ])->values(),
        ];
    }

    private function scopeRules(): array
    {
        return ['unit_id' => 'required_without:group_id|nullable|uuid', 'department_id' => 'nullable|uuid', 'group_id' => 'nullable|uuid'];
    }

    private function scope(Request $request, array $data): Scope
    {
        $church = $this->me($request)->church_id;
        if (! empty($data['group_id'])) {
            return Scope::group(ChurchGroup::query()->where('church_id', $church)->findOrFail($data['group_id']));
        }
        $unit = $this->unit($request, $data['unit_id']);

        return empty($data['department_id']) ? Scope::place($unit)
            : Scope::department($unit, Department::query()->where('church_id', $church)->findOrFail($data['department_id']));
    }

    private function user(Request $request, string $id): User
    {
        return User::query()->where('church_id', $this->me($request)->church_id)->findOrFail($id);
    }
}
