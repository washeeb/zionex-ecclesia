<?php

namespace App\Http\Controllers\Api;

use App\Domain\Care\Cases;
use App\Models\CareCarer;
use App\Models\CareCase;
use App\Models\CareNote;
use App\Models\ChurchUnit;
use App\Models\Member;
use App\Models\User;
use App\Security\Authorizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Pastoral care cases (part 3): only those the person may see; opening one is written to the audit trail. */
final class CareController
{
    use Concerns;

    public function index(Request $request, Cases $cases): JsonResponse
    {
        $me = $this->me($request);
        $this->mustCare($me);
        $f = $request->validate(['scope' => 'nullable|in:mine,all', 'status' => 'nullable|in:open,closed,all', 'kind' => 'nullable|string',
            'urgent' => 'nullable|boolean', 'unassigned' => 'nullable|boolean', 'due' => 'nullable|boolean', 'unit_id' => 'nullable|uuid',
            'member_id' => 'nullable|uuid', 'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:200']);
        $query = $cases->visible($me)
            ->when(($f['scope'] ?? 'mine') === 'mine', fn ($q) => $q->whereHas('carers', fn ($c) => $c->whereNull('removed_at')->where('user_id', $me->id)))
            ->when(($f['status'] ?? 'open') !== 'all', fn ($q) => $q->where('status', $f['status'] ?? 'open'))
            ->when($f['kind'] ?? null, fn ($q, $v) => $q->where('kind', $v))
            ->when($f['urgent'] ?? false, fn ($q) => $q->where('urgent', true))
            ->when($f['unassigned'] ?? false, fn ($q) => $q->whereDoesntHave('carers', fn ($c) => $c->whereNull('removed_at')))
            ->when($f['due'] ?? false, fn ($q) => $q->whereDate('next_contact_on', '<=', today()))
            ->when($f['unit_id'] ?? null, fn ($q, $v) => $q->whereIn('unit_id', MemberController::placesUnder($this->unit($request, $v))))
            ->when($f['member_id'] ?? null, fn ($q, $v) => $q->where('member_id', $v));
        $total = (clone $query)->count();
        $per = $f['per_page'] ?? 50;
        $page = $f['page'] ?? 1;
        $rows = $query->with('unit', 'member', 'carers.user')->orderByDesc('urgent')->orderByRaw('next_contact_on is null')->orderBy('next_contact_on')
            ->orderByDesc('number')->offset(($page - 1) * $per)->limit($per)->get();

        return response()->json(['rows' => $rows->map(fn (CareCase $c) => self::row($c)), 'total' => $total, 'page' => $page, 'per_page' => $per]);
    }

    /** What the screens need to raise a case: kinds, and the assemblies where the person may. */
    public function options(Request $request): JsonResponse
    {
        $me = $this->me($request);
        $this->mustCare($me);
        $authz = app(Authorizer::class);
        $manage = $authz->reach($me, 'care.manage');
        $units = ChurchUnit::query()->where('church_id', $me->church_id)->where('level', 'assembly')->where('is_active', true)
            ->whereIn('id', array_unique([...$manage, ...$authz->reach($me, 'care.view')]))->orderBy('name')->get();

        return response()->json(['kinds' => CareCase::KINDS, 'note_kinds' => CareNote::KINDS,
            'assemblies' => $units->map(fn (ChurchUnit $u) => ['id' => $u->id, 'name' => $u->name, 'manage' => in_array($u->id, $manage, true)])]);
    }

    public function store(Request $request, Cases $cases): JsonResponse
    {
        $me = $this->me($request);
        $d = $request->validate(['unit_id' => 'required|uuid', 'member_id' => 'nullable|uuid', 'person_name' => 'nullable|string|max:150',
            'person_phone' => 'nullable|string|max:30', 'kind' => 'required|string', 'summary' => 'required|string|max:5000',
            'confidential' => 'boolean', 'urgent' => 'boolean', 'carers' => 'array|max:10', 'carers.*' => 'uuid', 'next_contact_on' => 'nullable|date']);
        $member = ($d['member_id'] ?? null) ? Member::query()->where('church_id', $me->church_id)->findOrFail($d['member_id']) : null;
        $carers = User::query()->where('church_id', $me->church_id)->whereIn('id', $d['carers'] ?? [])->get()->all();
        $case = $cases->raise($me, $this->unit($request, $d['unit_id']), $member, $d['person_name'] ?? null, $d['person_phone'] ?? null, $d['kind'],
            $d['summary'], (bool) ($d['confidential'] ?? false), (bool) ($d['urgent'] ?? false), $carers, $d['next_contact_on'] ?? null);

        return response()->json(['id' => $case->id, 'reference' => $case->reference()], 201);
    }

    public function show(Request $request, Cases $cases, string $id): JsonResponse
    {
        $me = $this->me($request);
        $case = $this->find($request, $cases, $id);
        $cases->opened($me, $case);
        $work = $cases->mayWork($me, $case);
        $member = $case->member;
        $authz = app(Authorizer::class);

        return response()->json(self::row($case) + [
            'summary' => $case->summary, 'person_phone' => $case->person_phone,
            'member' => $member ? ['id' => $member->id, 'reference' => $member->reference(), 'phone' => $member->phone,
                'linked' => $authz->allows($me, 'members.view', $member->unit)] : null,
            'raised_by' => $case->raiser?->name, 'raised_on' => $case->created_at->toDateString(),
            'outcome' => $work ? $case->outcome : null, 'closed_at' => $case->closed_at?->toDateString(),
            'notes' => $work ? $case->notes()->with('writer')->orderByDesc('happened_on')->orderByDesc('created_at')->get()->map(fn (CareNote $n) => [
                'id' => $n->id, 'kind' => $n->kind, 'kind_label' => CareNote::KINDS[$n->kind] ?? $n->kind, 'happened_on' => $n->happened_on->toDateString(),
                'body' => $n->body, 'by' => $n->writer?->name, 'at' => $n->created_at?->toIso8601String()]) : null,
            'carer_rows' => $case->carers()->whereNull('removed_at')->with('user')->get()->map(fn (CareCarer $c) => ['id' => $c->id, 'user_id' => $c->user_id,
                'name' => $c->user->name, 'since' => $c->created_at->toDateString(), 'me' => $c->user_id === $me->id]),
            'can' => ['work' => $work, 'manage' => $cases->mayManage($me, $case), 'carer' => $cases->isCarer($me, $case)],
        ]);
    }

    public function update(Request $request, Cases $cases, string $id): JsonResponse
    {
        $d = $request->validate(['kind' => 'required|string', 'summary' => 'required|string|max:5000', 'confidential' => 'boolean', 'urgent' => 'boolean',
            'next_contact_on' => 'nullable|date']);
        $cases->update($this->me($request), $this->find($request, $cases, $id), $d['kind'], $d['summary'], (bool) ($d['confidential'] ?? false),
            (bool) ($d['urgent'] ?? false), $d['next_contact_on'] ?? null);

        return response()->json(['ok' => true]);
    }

    /** Staff who may be given the case (or a new case at an assembly). */
    public function carers(Request $request, Cases $cases): JsonResponse
    {
        $me = $this->me($request);
        $d = $request->validate(['case_id' => 'nullable|uuid', 'unit_id' => 'nullable|uuid']);
        if ($d['case_id'] ?? null) {
            $case = $this->find($request, $cases, $d['case_id']);
            abort_unless($cases->mayManage($me, $case), 403, 'You may not do that here.');
            $list = $cases->carersFor($case);
        } else {
            $unit = $this->unit($request, $d['unit_id'] ?? null);
            $this->must($request, 'care.manage', $unit);
            $list = $cases->carersFor($unit);
        }

        return response()->json($list->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name]));
    }

    public function give(Request $request, Cases $cases, string $id): JsonResponse
    {
        $d = $request->validate(['user_id' => 'required|uuid']);
        $to = User::query()->where('church_id', $this->me($request)->church_id)->findOrFail($d['user_id']);
        $cases->give($this->me($request), $this->find($request, $cases, $id), $to);

        return response()->json(['ok' => true], 201);
    }

    public function takeOff(Request $request, Cases $cases, string $id): JsonResponse
    {
        $carer = CareCarer::query()->where('church_id', $this->me($request)->church_id)->findOrFail($id);
        $this->find($request, $cases, $carer->care_case_id);
        $cases->takeOff($this->me($request), $carer);

        return response()->json(['ok' => true]);
    }

    public function note(Request $request, Cases $cases, string $id): JsonResponse
    {
        $d = $request->validate(['kind' => 'required|string', 'happened_on' => 'required|date', 'body' => 'required|string|max:5000',
            'next_contact_on' => 'nullable|date']);
        $cases->note($this->me($request), $this->find($request, $cases, $id), $d['kind'], $d['happened_on'], $d['body'], $d['next_contact_on'] ?? null);

        return response()->json(['ok' => true], 201);
    }

    public function close(Request $request, Cases $cases, string $id): JsonResponse
    {
        $d = $request->validate(['outcome' => 'required|string|max:5000']);
        $cases->close($this->me($request), $this->find($request, $cases, $id), $d['outcome']);

        return response()->json(['ok' => true]);
    }

    public function reopen(Request $request, Cases $cases, string $id): JsonResponse
    {
        $d = $request->validate(['reason' => 'required|string|max:255']);
        $cases->reopen($this->me($request), $this->find($request, $cases, $id), $d['reason']);

        return response()->json(['ok' => true]);
    }

    /** @return array<string, mixed> */
    public static function row(CareCase $c): array
    {
        $carers = $c->carers->whereNull('removed_at');

        return ['id' => $c->id, 'reference' => $c->reference(), 'person' => $c->personName(), 'member_id' => $c->member_id, 'unit' => $c->unit->name,
            'unit_id' => $c->unit_id, 'kind' => $c->kind, 'kind_label' => CareCase::KINDS[$c->kind] ?? $c->kind, 'urgent' => $c->urgent,
            'confidential' => $c->confidential, 'status' => $c->status, 'next_contact_on' => $c->next_contact_on?->toDateString(),
            'overdue' => $c->status === 'open' && $c->next_contact_on !== null && $c->next_contact_on->lt(today()),
            'carers' => $carers->map(fn (CareCarer $x) => $x->user->name)->values(), 'opened_on' => $c->created_at->toDateString()];
    }

    private function find(Request $request, Cases $cases, string $id): CareCase
    {
        $case = CareCase::query()->where('church_id', $this->me($request)->church_id)->findOrFail($id);
        // Not there, as far as anyone without the need to know can tell.
        abort_unless($cases->maySee($this->me($request), $case), 404);

        return $case;
    }

    private function mustCare(User $me): void
    {
        $authz = app(Authorizer::class);
        abort_unless($authz->holdsAnywhere($me, 'care.view') || $authz->holdsAnywhere($me, 'care.manage')
            || CareCarer::query()->whereNull('removed_at')->where('user_id', $me->id)->exists()
            || CareCase::query()->where('raised_by', $me->id)->exists(), 403, 'You may not see pastoral care.');
    }
}
