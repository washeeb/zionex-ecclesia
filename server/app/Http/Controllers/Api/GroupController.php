<?php

namespace App\Http\Controllers\Api;

use App\Domain\Groups\Groups;
use App\Models\ChurchGroup;
use App\Models\ChurchUnit;
use App\Models\Department;
use App\Models\DepartmentMember;
use App\Models\GroupMeeting;
use App\Models\GroupMember;
use App\Models\Member;
use App\Security\Authorizer;
use App\Security\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Groups and ministries (part 4): a group's people and meetings, who serves in each department, and the leaders. */
final class GroupController
{
    use Concerns;

    private const RATE_OF = 8;

    public function show(Request $request, Groups $groups, string $id): JsonResponse
    {
        $me = $this->me($request);
        $group = $this->group($request, $groups, $id);
        $meetings = $group->meetings()->withCount('present')->orderByDesc('held_on')->limit(30)->get();
        $recent = $meetings->take(self::RATE_OF);
        $presence = DB::table('group_meeting_attendances')->whereIn('group_meeting_id', $recent->pluck('id'))->selectRaw('member_id, count(*) as n')
            ->groupBy('member_id')->pluck('n', 'member_id');
        $lastSeen = DB::table('group_meeting_attendances')->join('group_meetings', 'group_meetings.id', '=', 'group_meeting_attendances.group_meeting_id')
            ->where('group_meetings.group_id', $group->id)->selectRaw('member_id, max(held_on) as last')->groupBy('member_id')->pluck('last', 'member_id');
        $rows = $group->memberships()->with('member.unit')->orderByRaw("case role when 'leader' then 0 when 'assistant' then 1 when 'secretary' then 2 else 3 end")
            ->orderBy('joined_on')->get();
        $person = fn (GroupMember $gm) => ['id' => $gm->id, 'member' => ['id' => $gm->member->id, 'name' => $gm->member->name(), 'reference' => $gm->member->reference(),
            'phone' => $gm->member->phone, 'unit' => $gm->member->unit->name], 'role' => $gm->role, 'role_label' => GroupMember::ROLES[$gm->role],
            'joined_on' => $gm->joined_on->toDateString(), 'left_on' => $gm->left_on?->toDateString(),
            'present' => (int) ($presence[$gm->member_id] ?? 0), 'last_seen' => isset($lastSeen[$gm->member_id]) ? substr((string) $lastSeen[$gm->member_id], 0, 10) : null];

        return response()->json([
            'id' => $group->id, 'name' => $group->name, 'kind' => $group->kind, 'kind_label' => ChurchGroup::KINDS[$group->kind] ?? $group->kind,
            'is_active' => $group->is_active, 'unit' => $group->unit->only('id', 'name'), 'department' => $group->department?->only('id', 'name'),
            'members' => $rows->whereNull('left_on')->map($person)->values(), 'former' => $rows->whereNotNull('left_on')->map($person)->values(),
            'meetings' => $meetings->map(fn (GroupMeeting $m) => ['id' => $m->id, 'held_on' => $m->held_on->toDateString(), 'topic' => $m->topic,
                'present' => $m->present_count, 'visitors' => $m->visitors]),
            'rate_of' => $recent->count(), 'roles' => GroupMember::ROLES,
            'can' => ['manage' => $groups->mayManage($me, $group), 'record' => $groups->mayRecord($me, $group)],
        ]);
    }

    /** Active members who may join: at the group's place or under it, not in it now. */
    public function candidates(Request $request, Groups $groups, string $id): JsonResponse
    {
        $group = $this->group($request, $groups, $id);
        abort_unless($groups->mayManage($this->me($request), $group), 403, 'You may not do that here.');
        $q = (string) $request->validate(['q' => 'required|string|min:2|max:100'])['q'];
        $query = Member::query()->where('church_id', $group->church_id)->where('status', 'active')->whereIn('unit_id', MemberController::placesUnder($group->unit))
            ->whereDoesntHave('groupMemberships', fn ($g) => $g->where('group_id', $group->id)->whereNull('left_on'));
        MemberController::searchWords($query, $q);

        return response()->json($query->with('unit')->orderBy('first_name')->limit(10)->get()->map(fn (Member $m) => ['id' => $m->id, 'name' => $m->name(),
            'reference' => $m->reference(), 'unit' => $m->unit->name, 'phone' => $m->phone]));
    }

    public function join(Request $request, Groups $groups, string $id): JsonResponse
    {
        $d = $request->validate(['member_id' => 'required|uuid', 'role' => 'nullable|string', 'joined_on' => 'nullable|date']);
        $group = $this->group($request, $groups, $id);
        $member = Member::query()->where('church_id', $group->church_id)->findOrFail($d['member_id']);
        $groups->join($this->me($request), $group, $member, $d['role'] ?? 'member', $d['joined_on'] ?? null);

        return response()->json(['ok' => true], 201);
    }

    public function role(Request $request, Groups $groups, string $id): JsonResponse
    {
        $groups->setRole($this->me($request), $this->membership($request, $groups, $id), $request->validate(['role' => 'required|string'])['role']);

        return response()->json(['ok' => true]);
    }

    public function leave(Request $request, Groups $groups, string $id): JsonResponse
    {
        $groups->leave($this->me($request), $this->membership($request, $groups, $id), $request->validate(['left_on' => 'nullable|date'])['left_on'] ?? null);

        return response()->json(['ok' => true]);
    }

    /** The register for a day: who was in the group then, who is marked present, the topic and visitors. */
    public function register(Request $request, Groups $groups, string $id): JsonResponse
    {
        $group = $this->group($request, $groups, $id);
        $day = $request->validate(['on' => 'required|date'])['on'];
        $meeting = $group->meetings()->whereDate('held_on', $day)->first();
        $ids = $groups->rosterOn($group, substr($day, 0, 10));

        return response()->json(['held_on' => substr($day, 0, 10), 'topic' => $meeting?->topic, 'visitors' => $meeting?->visitors ?? 0, 'recorded' => (bool) $meeting,
            'present' => $meeting ? $meeting->present()->pluck('members.id') : [],
            'people' => Member::query()->whereIn('id', $ids)->orderBy('first_name')->get()->map(fn (Member $m) => ['id' => $m->id, 'name' => $m->name()])]);
    }

    public function meeting(Request $request, Groups $groups, string $id): JsonResponse
    {
        $d = $request->validate(['held_on' => 'required|date', 'topic' => 'nullable|string|max:200', 'visitors' => 'nullable|integer|min:0|max:10000',
            'present' => 'present|array|max:2000', 'present.*' => 'uuid']);
        $m = $groups->meeting($this->me($request), $this->group($request, $groups, $id), $d['held_on'], $d['topic'] ?? null, (int) ($d['visitors'] ?? 0), $d['present']);

        return response()->json(['id' => $m->id]);
    }

    /** Who serves in each department, where the person may see both departments and members. */
    public function ministries(Request $request): JsonResponse
    {
        $f = $request->validate(['department_id' => 'nullable|uuid', 'unit_id' => 'nullable|uuid', 'role' => 'nullable|string', 'q' => 'nullable|string|max:100',
            'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:200', 'all' => 'nullable|boolean']);
        $query = $this->seenServing($request)
            ->when($f['department_id'] ?? null, fn ($q, $v) => $q->where('department_members.department_id', $v))
            ->when($f['unit_id'] ?? null, fn ($q, $v) => $q->whereIn('department_members.unit_id', MemberController::placesUnder($this->unit($request, $v))))
            ->when($f['role'] ?? null, fn ($q, $v) => $q->where('department_members.role', $v))
            ->when($f['q'] ?? null, fn ($q, $v) => $q->whereHas('member', fn ($m) => MemberController::searchWords($m, $v)));
        $total = (clone $query)->count();
        $per = ($f['all'] ?? false) ? 5000 : ($f['per_page'] ?? 50);
        $page = ($f['all'] ?? false) ? 1 : ($f['page'] ?? 1);
        $authz = app(Authorizer::class);
        $me = $this->me($request);
        $rows = $query->with('member', 'department', 'unit')->join('members', 'members.id', '=', 'department_members.member_id')
            ->orderBy('members.first_name')->select('department_members.*')->offset(($page - 1) * $per)->limit($per)->get();

        return response()->json(['rows' => $rows->map(fn (DepartmentMember $d) => ['id' => $d->id, 'department' => $d->department->only('id', 'name'),
            'unit' => $d->unit->name, 'member' => ['id' => $d->member->id, 'name' => $d->member->name(), 'reference' => $d->member->reference(), 'phone' => $d->member->phone],
            'role' => $d->role, 'role_label' => GroupMember::ROLES[$d->role], 'joined_on' => $d->joined_on->toDateString(),
            'can_manage' => $authz->allows($me, 'groups.manage', Scope::department($d->unit, $d->department))]), 'total' => $total, 'page' => $page, 'per_page' => $per,
            'roles' => GroupMember::ROLES, 'can_add' => $authz->holdsAnywhere($me, 'groups.manage')]);
    }

    public function joinDepartment(Request $request, Groups $groups): JsonResponse
    {
        $d = $request->validate(['department_id' => 'required|uuid', 'member_id' => 'required|uuid', 'role' => 'nullable|string', 'joined_on' => 'nullable|date']);
        $me = $this->me($request);
        $department = Department::query()->where('church_id', $me->church_id)->findOrFail($d['department_id']);
        $member = Member::query()->where('church_id', $me->church_id)->findOrFail($d['member_id']);
        $groups->joinDepartment($me, $department, $member, $d['role'] ?? 'member', $d['joined_on'] ?? null);

        return response()->json(['ok' => true], 201);
    }

    public function departmentRole(Request $request, Groups $groups, string $id): JsonResponse
    {
        $groups->setRole($this->me($request), $this->serving($request, $id), $request->validate(['role' => 'required|string'])['role']);

        return response()->json(['ok' => true]);
    }

    public function leaveDepartment(Request $request, Groups $groups, string $id): JsonResponse
    {
        $groups->leave($this->me($request), $this->serving($request, $id), $request->validate(['left_on' => 'nullable|date'])['left_on'] ?? null);

        return response()->json(['ok' => true]);
    }

    /** Everyone leading a group or a department (leader, assistant, secretary) that the person may see. */
    public function leaders(Request $request): JsonResponse
    {
        $me = $this->me($request);
        $authz = app(Authorizer::class);
        $out = [];
        $groups = ChurchGroup::query()->where('church_id', $me->church_id)->where('is_active', true)->with('unit', 'department')->get()
            ->filter(fn (ChurchGroup $g) => $authz->allows($me, 'groups.view', Scope::group($g)) && $authz->allows($me, 'members.view', Scope::group($g)));
        foreach (GroupMember::query()->whereIn('group_id', $groups->pluck('id'))->whereNull('left_on')->where('role', '!=', 'member')->with('member')->get() as $gm) {
            $g = $groups->firstWhere('id', $gm->group_id);
            $out[] = ['what' => 'group', 'id' => $g->id, 'name' => $g->name, 'unit' => $g->unit->name, 'department' => $g->department?->name,
                'role' => GroupMember::ROLES[$gm->role], 'member' => ['id' => $gm->member->id, 'name' => $gm->member->name(), 'phone' => $gm->member->phone, 'email' => $gm->member->email]];
        }
        foreach ($this->seenServing($request)->where('department_members.role', '!=', 'member')->with('member', 'department', 'unit')->get() as $d) {
            $out[] = ['what' => 'department', 'id' => $d->department_id, 'name' => $d->department->name, 'unit' => $d->unit->name, 'department' => $d->department->name,
                'role' => GroupMember::ROLES[$d->role], 'member' => ['id' => $d->member->id, 'name' => $d->member->name(), 'phone' => $d->member->phone, 'email' => $d->member->email]];
        }
        usort($out, fn ($a, $b) => [$a['what'] === 'department' ? 0 : 1, $a['name'], $a['unit']] <=> [$b['what'] === 'department' ? 0 : 1, $b['name'], $b['unit']]);

        return response()->json($out);
    }

    /** Current department places the person may see (departments.view and members.view there). */
    private function seenServing(Request $request): Builder
    {
        $me = $this->me($request);
        $authz = app(Authorizer::class);
        abort_unless($authz->holdsAnywhere($me, 'departments.view') || $authz->holdsAnywhere($me, 'groups.view'), 403, 'You may not see ministries.');
        $pairs = DepartmentMember::query()->where('church_id', $me->church_id)->whereNull('left_on')->select('department_id', 'unit_id')->distinct()->get();
        $units = ChurchUnit::query()->whereIn('id', $pairs->pluck('unit_id'))->get()->keyBy('id');
        $departments = Department::query()->whereIn('id', $pairs->pluck('department_id'))->get()->keyBy('id');
        $seen = $pairs->filter(function ($p) use ($me, $authz, $units, $departments) {
            $s = Scope::department($units[$p->unit_id], $departments[$p->department_id]);

            return $authz->allows($me, 'departments.view', $s) && $authz->allows($me, 'members.view', $s);
        });

        return DepartmentMember::query()->where('department_members.church_id', $me->church_id)->whereNull('department_members.left_on')
            ->where(fn ($q) => $seen->isEmpty() ? $q->whereRaw('1 = 0') : $seen->each(fn ($p) => $q->orWhere(fn ($w) => $w->where('department_members.department_id', $p->department_id)
                ->where('department_members.unit_id', $p->unit_id))));
    }

    private function group(Request $request, Groups $groups, string $id): ChurchGroup
    {
        $group = ChurchGroup::query()->where('church_id', $this->me($request)->church_id)->findOrFail($id);
        abort_unless($groups->mayView($this->me($request), $group), 404);

        return $group;
    }

    private function membership(Request $request, Groups $groups, string $id): GroupMember
    {
        $gm = GroupMember::query()->where('church_id', $this->me($request)->church_id)->findOrFail($id);
        $this->group($request, $groups, $gm->group_id);

        return $gm;
    }

    private function serving(Request $request, string $id): DepartmentMember
    {
        return DepartmentMember::query()->where('church_id', $this->me($request)->church_id)->findOrFail($id);
    }
}
