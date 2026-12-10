<?php

namespace App\Http\Controllers\Api;

use App\Domain\Members\FollowUps;
use App\Domain\Members\Members;
use App\Models\FollowUp;
use App\Models\Member;
use App\Models\User;
use App\Security\Authorizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Follow-ups: the person's own (to-do) and, for those who manage members, everyone's at their assemblies. */
final class FollowUpController
{
    use Concerns;

    public function index(Request $request, Members $members): JsonResponse
    {
        $me = $this->me($request);
        $f = $request->validate(['scope' => 'nullable|in:mine,all', 'status' => 'nullable|in:open,done,cancelled,all']);
        $all = ($f['scope'] ?? 'mine') === 'all';
        abort_if($all && ! app(Authorizer::class)->holdsAnywhere($me, 'members.view'), 403, 'You may not see members.');
        $units = app(Authorizer::class)->reach($me, 'members.view');
        $rows = FollowUp::query()->where('church_id', $me->church_id)
            ->when(! $all, fn ($q) => $q->where('assigned_to', $me->id))
            ->when($all, fn ($q) => $q->whereHas('member', fn ($m) => $m->whereIn('unit_id', $units)))
            ->when(($f['status'] ?? 'open') !== 'all', fn ($q) => $q->where('status', $f['status'] ?? 'open'))
            ->with('member.unit', 'assignee')->orderBy('due_on')->limit(1000)->get();

        return response()->json($rows->map(function (FollowUp $x) use ($me, $members) {
            $manage = $members->mayChange($me, $x->member);

            return ['id' => $x->id, 'kind' => $x->kind, 'due_on' => $x->due_on->toDateString(), 'status' => $x->status,
                'overdue' => $x->status === 'open' && $x->due_on->lt(today()),
                'member' => ['id' => $x->member->id, 'name' => $x->member->name(), 'reference' => $x->member->reference(), 'phone' => $x->member->phone,
                    'unit' => $x->member->unit->name],
                'assignee' => $x->assignee?->only('id', 'name'), 'outcome' => $manage || $x->assigned_to === $me->id ? $x->outcome : null,
                'can_close' => $x->status === 'open' && ($manage || $x->assigned_to === $me->id), 'can_manage' => $manage];
        }));
    }

    public function store(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['kind' => 'required|string', 'due_on' => 'nullable|date', 'assigned_to' => 'nullable|uuid']);
        $member = Member::query()->where('church_id', $this->me($request)->church_id)->findOrFail($id);
        $f = $this->give($request, $member, $data);

        return response()->json(['id' => $f->id], 201);
    }

    /** Shared with adding a first-timer, who can be given a follow-up in the same step. */
    public function give(Request $request, Member $member, array $data): FollowUp
    {
        return app(FollowUps::class)->add($this->me($request), $member, (string) $data['kind'], $data['due_on'] ?? null, $this->staff($request, $data['assigned_to'] ?? null));
    }

    public function reassign(Request $request, FollowUps $followUps, string $id): JsonResponse
    {
        $data = $request->validate(['assigned_to' => 'nullable|uuid']);
        $followUps->reassign($this->me($request), $this->followUp($request, $id), $this->staff($request, $data['assigned_to'] ?? null));

        return response()->json(['ok' => true]);
    }

    public function done(Request $request, FollowUps $followUps, string $id): JsonResponse
    {
        $data = $request->validate(['outcome' => 'required|string|max:5000']);
        $followUps->done($this->me($request), $this->followUp($request, $id), $data['outcome']);

        return response()->json(['ok' => true]);
    }

    public function cancel(Request $request, FollowUps $followUps, string $id): JsonResponse
    {
        $data = $request->validate(['reason' => 'required|string|max:255']);
        $followUps->cancel($this->me($request), $this->followUp($request, $id), $data['reason']);

        return response()->json(['ok' => true]);
    }

    /** Staff who may be given a follow-up for this member. */
    public function assignees(Request $request, Members $members, FollowUps $followUps, string $id): JsonResponse
    {
        $member = Member::query()->where('church_id', $this->me($request)->church_id)->findOrFail($id);
        abort_unless($members->mayChange($this->me($request), $member), 403, 'You may not do that here.');

        return response()->json($followUps->assignees($member)->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name]));
    }

    /** Staff for a new first-timer at an assembly (no record yet): who may see members there. */
    public function assigneesAt(Request $request): JsonResponse
    {
        $unit = $this->unit($request, $request->validate(['unit_id' => 'required|uuid'])['unit_id']);
        $this->must($request, 'members.manage', $unit);
        $authz = app(Authorizer::class);

        return response()->json(User::query()->where('church_id', $unit->church_id)->where('is_active', true)->orderBy('name')->get()
            ->filter(fn (User $u) => $authz->allows($u, 'members.view', $unit))->values()->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name]));
    }

    private function followUp(Request $request, string $id): FollowUp
    {
        $f = FollowUp::query()->where('church_id', $this->me($request)->church_id)->findOrFail($id);
        abort_unless($f->assigned_to === $this->me($request)->id || app(Members::class)->mayView($this->me($request), $f->member), 404);

        return $f;
    }

    private function staff(Request $request, ?string $id): ?User
    {
        return $id ? User::query()->where('church_id', $this->me($request)->church_id)->findOrFail($id) : null;
    }
}
