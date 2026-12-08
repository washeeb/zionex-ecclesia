<?php

namespace App\Http\Controllers\Api;

use App\Domain\Staff\StaffService;
use App\Security\Authorizer;
use App\Security\RoleCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The signed-in person's own account: what they may open (for the menu), their password, and the bell. */
final class AccountController
{
    use Concerns;

    /** Permissions the person holds anywhere, and their rank: the menu shows what they can open. */
    public function access(Request $request, Authorizer $authz): JsonResponse
    {
        $me = $this->me($request);

        return response()->json([
            'permissions' => collect(array_keys(RoleCatalog::PERMISSIONS))->filter(fn ($p) => $authz->holdsAnywhere($me, $p))->values(),
            'church_wide' => collect(array_keys(RoleCatalog::PERMISSIONS))->filter(fn ($p) => $authz->allows($me, $p))->values(),
            'rank' => $authz->rank($me),
        ]);
    }

    public function password(Request $request, StaffService $staff): JsonResponse
    {
        $data = $request->validate(['current' => 'required|string', 'password' => 'required|string|max:200|confirmed']);
        $staff->changeOwnPassword($this->me($request), $data['current'], $data['password']);

        return response()->json(['changed' => true]);
    }

    public function notifications(Request $request): JsonResponse
    {
        $me = $this->me($request);

        return response()->json([
            'unread' => $me->unreadNotifications()->count(),
            'items' => $me->notifications()->latest()->limit(30)->get()->map(fn ($n) => ['id' => $n->id, 'read' => $n->read_at !== null,
                'at' => $n->created_at] + $n->data),
        ]);
    }

    public function readNotifications(Request $request): JsonResponse
    {
        $request->validate(['id' => 'nullable|uuid']);
        $this->me($request)->unreadNotifications()->when($request->input('id'), fn ($q, $id) => $q->whereKey($id))->update(['read_at' => now()]);

        return $this->notifications($request);
    }
}
