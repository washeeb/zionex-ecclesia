<?php

namespace App\Http\Controllers\Api;

use App\Domain\MemberApp\MemberProfile;
use App\Models\MemberChange;
use App\Security\Authorizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Changes members asked for in the member app (part 11a), for the office to approve or decline. */
final class MemberChangeController
{
    use Concerns;

    public function index(Request $request, MemberProfile $profile): JsonResponse
    {
        $me = $this->me($request);
        abort_unless(app(Authorizer::class)->holdsAnywhere($me, 'members.manage'), 403, 'You may not change members.');

        return response()->json($profile->waiting($me)->map(fn (MemberChange $c) => ['id' => $c->id, 'asked_at' => $c->created_at,
            'member' => ['id' => $c->member->id, 'name' => $c->member->name(), 'reference' => $c->member->reference(), 'unit' => $c->member->unit->name],
            'changes' => collect($c->changes)->map(fn ($to, $field) => ['field' => $field, 'from' => $field === 'date_of_birth'
                ? $c->member->date_of_birth?->toDateString() : $c->member->{$field}, 'to' => $to])->values()])->values());
    }

    public function approve(Request $request, MemberProfile $profile, string $id): JsonResponse
    {
        $change = $profile->approve($this->me($request), $this->find($request, $id));

        return response()->json(['id' => $change->id, 'status' => $change->status]);
    }

    public function decline(Request $request, MemberProfile $profile, string $id): JsonResponse
    {
        $data = $request->validate(['reason' => 'required|string|max:255']);
        $change = $profile->decline($this->me($request), $this->find($request, $id), $data['reason']);

        return response()->json(['id' => $change->id, 'status' => $change->status]);
    }

    private function find(Request $request, string $id): MemberChange
    {
        return MemberChange::query()->where('church_id', $this->me($request)->church_id)->findOrFail($id);
    }
}
