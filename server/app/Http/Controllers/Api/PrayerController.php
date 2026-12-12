<?php

namespace App\Http\Controllers\Api;

use App\Domain\Care\Prayers;
use App\Models\ChurchUnit;
use App\Models\Member;
use App\Models\PrayerChain;
use App\Models\PrayerMark;
use App\Models\PrayerRequest;
use App\Models\User;
use App\Security\Authorizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Prayer requests and prayer chains (part 3). Lists show only what the person may read, and every list read is recorded. */
final class PrayerController
{
    use Concerns;

    public function index(Request $request, Prayers $prayers): JsonResponse
    {
        $me = $this->me($request);
        $f = $request->validate(['status' => 'nullable|in:open,answered,closed,all', 'sharing' => 'nullable|in:pastors,chain,church',
            'chain_id' => 'nullable|uuid', 'mine' => 'nullable|boolean', 'unit_id' => 'nullable|uuid', 'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:200']);
        $query = $prayers->visible($me)
            ->when(($f['status'] ?? 'open') !== 'all', fn ($q) => $q->where('status', $f['status'] ?? 'open'))
            ->when($f['sharing'] ?? null, fn ($q, $v) => $q->where('sharing', $v))
            ->when($f['chain_id'] ?? null, fn ($q, $v) => $q->where('prayer_chain_id', $v))
            ->when($f['mine'] ?? false, fn ($q) => $q->where('received_by', $me->id))
            ->when($f['unit_id'] ?? null, fn ($q, $v) => $q->whereIn('unit_id', MemberController::placesUnder($this->unit($request, $v))));
        $total = (clone $query)->count();
        $per = $f['per_page'] ?? 50;
        $page = $f['page'] ?? 1;
        $rows = $query->with('unit', 'member', 'chain', 'receiver')->withCount('marks')->orderByDesc('created_at')->offset(($page - 1) * $per)->limit($per)->get();
        $prayers->read($me, $rows->pluck('id')->all());
        $mine = PrayerMark::query()->where('user_id', $me->id)->whereIn('prayer_request_id', $rows->pluck('id'))->pluck('prayed_at', 'prayer_request_id');
        $authz = app(Authorizer::class);

        return response()->json(['rows' => $rows->map(function (PrayerRequest $p) use ($me, $prayers, $mine, $authz) {
            $look = $prayers->mayLook($me, $p);

            return ['id' => $p->id, 'on' => $p->created_at->toDateString(), 'unit' => $p->unit->name,
                'person' => $p->anonymous && ! $look ? 'Anonymous' : $p->personName(), 'anonymous' => $p->anonymous,
                'member_id' => $p->anonymous && ! $look ? null : $p->member_id, 'request' => $p->request, 'sharing' => $p->sharing,
                'sharing_label' => PrayerRequest::SHARING[$p->sharing], 'chain' => $p->chain?->name, 'status' => $p->status, 'testimony' => $p->testimony,
                'answered_on' => $p->answered_at?->toDateString(), 'received_by' => $look ? ($p->from_app ? 'The member, in the app' : $p->receiver?->name) : null, 'prayed' => $p->marks_count,
                'i_prayed' => isset($mine[$p->id]) ? (string) $mine[$p->id] : null, 'care_case_id' => $look ? $p->care_case_id : null,
                'can' => ['look' => $look, 'case' => $p->status === 'open' && ! $p->care_case_id && $p->unit->level === 'assembly'
                    && $authz->allows($me, 'care.manage', $p->unit)]];
        }), 'total' => $total, 'page' => $page, 'per_page' => $per]);
    }

    /** Places where the person may take down a request, each with the chains it may go to; and their chains. */
    public function options(Request $request, Prayers $prayers): JsonResponse
    {
        $me = $this->me($request);
        $authz = app(Authorizer::class);
        $manage = $authz->reach($me, 'care.manage');
        $reach = array_unique([...$manage, ...$authz->reach($me, 'care.view'), ...$authz->reach($me, 'members.manage')]);
        $units = ChurchUnit::query()->where('church_id', $me->church_id)->where('is_active', true)->whereIn('id', $reach)->orderBy('name')->get();

        return response()->json(['sharing' => PrayerRequest::SHARING,
            'places' => $units->map(fn (ChurchUnit $u) => ['id' => $u->id, 'name' => $u->name, 'level' => $u->level, 'manage' => in_array($u->id, $manage, true),
                'chains' => $prayers->chainsFor($u)->map(fn (PrayerChain $c) => ['id' => $c->id, 'name' => $c->name])]),
            'my_chains' => PrayerChain::query()->whereIn('id', $prayers->chainsOf($me))->orderBy('name')->get(['id', 'name']),
            'manage' => $authz->holdsAnywhere($me, 'care.manage')]);
    }

    public function store(Request $request, Prayers $prayers): JsonResponse
    {
        $me = $this->me($request);
        $d = $request->validate(['unit_id' => 'required|uuid', 'member_id' => 'nullable|uuid', 'person_name' => 'nullable|string|max:150',
            'anonymous' => 'boolean', 'request' => 'required|string|max:3000', 'sharing' => 'required|string', 'chain_id' => 'nullable|uuid']);
        $member = ($d['member_id'] ?? null) ? Member::query()->where('church_id', $me->church_id)->findOrFail($d['member_id']) : null;
        $chain = ($d['chain_id'] ?? null) ? PrayerChain::query()->where('church_id', $me->church_id)->findOrFail($d['chain_id']) : null;
        $p = $prayers->record($me, $this->unit($request, $d['unit_id']), $member, $d['person_name'] ?? null, (bool) ($d['anonymous'] ?? false),
            $d['request'], $d['sharing'], $chain);

        return response()->json(['id' => $p->id], 201);
    }

    public function prayed(Request $request, Prayers $prayers, string $id): JsonResponse
    {
        $prayers->prayed($this->me($request), $this->find($request, $prayers, $id));

        return response()->json(['ok' => true]);
    }

    public function answered(Request $request, Prayers $prayers, string $id): JsonResponse
    {
        $d = $request->validate(['testimony' => 'nullable|string|max:3000']);
        $prayers->answered($this->me($request), $this->find($request, $prayers, $id), $d['testimony'] ?? null);

        return response()->json(['ok' => true]);
    }

    public function close(Request $request, Prayers $prayers, string $id): JsonResponse
    {
        $d = $request->validate(['reason' => 'required|string|max:255']);
        $prayers->close($this->me($request), $this->find($request, $prayers, $id), $d['reason']);

        return response()->json(['ok' => true]);
    }

    public function toCase(Request $request, Prayers $prayers, string $id): JsonResponse
    {
        $me = $this->me($request);
        $d = $request->validate(['kind' => 'required|string', 'confidential' => 'boolean', 'carers' => 'array|max:10', 'carers.*' => 'uuid']);
        $carers = User::query()->where('church_id', $me->church_id)->whereIn('id', $d['carers'] ?? [])->get()->all();
        $case = $prayers->toCase($me, $this->find($request, $prayers, $id), $d['kind'], (bool) ($d['confidential'] ?? false), $carers);

        return response()->json(['id' => $case->id, 'reference' => $case->reference()], 201);
    }

    /** Prayer chains at the places where the person gives out care, with who is on them. */
    public function chains(Request $request): JsonResponse
    {
        $me = $this->me($request);
        abort_unless(app(Authorizer::class)->holdsAnywhere($me, 'care.manage'), 403, 'You may not change prayer chains.');
        $chains = PrayerChain::query()->where('church_id', $me->church_id)->whereIn('unit_id', app(Authorizer::class)->reach($me, 'care.manage'))
            ->with('unit', 'users')->orderBy('name')->get();

        return response()->json($chains->map(fn (PrayerChain $c) => ['id' => $c->id, 'name' => $c->name, 'unit' => $c->unit->name, 'unit_id' => $c->unit_id,
            'is_active' => $c->is_active, 'members' => $c->users->sortBy('name')->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name])->values()]));
    }

    /** Open staff accounts that may be put on a chain. */
    public function people(Request $request): JsonResponse
    {
        $me = $this->me($request);
        abort_unless(app(Authorizer::class)->holdsAnywhere($me, 'care.manage'), 403, 'You may not change prayer chains.');

        return response()->json(User::query()->where('church_id', $me->church_id)->where('is_active', true)
            ->whereDoesntHave('roleAssignments', fn ($a) => $a->whereHas('role', fn ($r) => $r->where('key', 'support')))
            ->orderBy('name')->get(['id', 'name']));
    }

    public function storeChain(Request $request, Prayers $prayers): JsonResponse
    {
        $d = $request->validate(['unit_id' => 'required|uuid', 'name' => 'required|string|max:100']);
        $chain = $prayers->addChain($this->me($request), $this->unit($request, $d['unit_id']), $d['name']);

        return response()->json(['id' => $chain->id], 201);
    }

    public function renameChain(Request $request, Prayers $prayers, string $id): JsonResponse
    {
        $prayers->renameChain($this->me($request), $this->chain($request, $id), $request->validate(['name' => 'required|string|max:100'])['name']);

        return response()->json(['ok' => true]);
    }

    public function closeChain(Request $request, Prayers $prayers, string $id): JsonResponse
    {
        $prayers->setChainActive($this->me($request), $this->chain($request, $id), false, $request->validate(['reason' => 'required|string|max:255'])['reason']);

        return response()->json(['ok' => true]);
    }

    public function reopenChain(Request $request, Prayers $prayers, string $id): JsonResponse
    {
        $prayers->setChainActive($this->me($request), $this->chain($request, $id), true, $request->validate(['reason' => 'required|string|max:255'])['reason']);

        return response()->json(['ok' => true]);
    }

    public function chainMembers(Request $request, Prayers $prayers, string $id): JsonResponse
    {
        $d = $request->validate(['user_ids' => 'present|array|max:200', 'user_ids.*' => 'uuid']);
        $users = User::query()->where('church_id', $this->me($request)->church_id)->whereIn('id', $d['user_ids'])->get()->all();
        $prayers->setChainMembers($this->me($request), $this->chain($request, $id), $users);

        return response()->json(['ok' => true]);
    }

    private function find(Request $request, Prayers $prayers, string $id): PrayerRequest
    {
        $p = PrayerRequest::query()->where('church_id', $this->me($request)->church_id)->findOrFail($id);
        abort_unless($prayers->mayRead($this->me($request), $p), 404);

        return $p;
    }

    private function chain(Request $request, string $id): PrayerChain
    {
        return PrayerChain::query()->where('church_id', $this->me($request)->church_id)->findOrFail($id);
    }
}
