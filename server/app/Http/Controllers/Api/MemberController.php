<?php

namespace App\Http\Controllers\Api;

use App\Domain\Attendance\CheckIns;
use App\Domain\Attendance\Children;
use App\Domain\Care\Cases;
use App\Domain\Groups\Groups;
use App\Domain\Members\Households;
use App\Domain\Members\Members;
use App\Models\CareCase;
use App\Models\ChurchUnit;
use App\Models\FollowUp;
use App\Models\GroupMember;
use App\Models\Household;
use App\Models\JourneyStage;
use App\Models\Member;
use App\Models\MemberConsent;
use App\Models\MemberMilestone;
use App\Models\User;
use App\Security\Authorizer;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;
use ZionEX\Platform\Audit\AuditLog;

/**
 * Members and visitors (part 2a): the list (searched and paged on the server, as a denomination has many), one
 * person's record, and the changes to it. Everything is limited to the assemblies where the person may see members.
 */
final class MemberController
{
    use Concerns;

    private const MOST = 50000;

    public function index(Request $request, Members $members): JsonResponse
    {
        $me = $this->me($request);
        abort_unless(app(Authorizer::class)->holdsAnywhere($me, 'members.view'), 403, 'You may not see members.');
        $f = $request->validate(['q' => 'nullable|string|max:100', 'unit_id' => 'nullable|uuid', 'stage_id' => 'nullable|uuid',
            'status' => 'nullable|in:active,all,moved_away,died,left,erased', 'household_id' => 'nullable|uuid',
            'stage_key' => 'nullable|string|max:30', 'followup' => 'nullable|in:none', 'since' => 'nullable|date',
            'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:200', 'all' => 'nullable|boolean']);

        $query = $members->visible($me)
            ->when(($f['status'] ?? 'active') !== 'all', fn ($q) => $q->where('status', $f['status'] ?? 'active'))
            ->when($f['unit_id'] ?? null, fn ($q, $v) => $q->whereIn('unit_id', $this->under($request, $v)))
            ->when($f['stage_id'] ?? null, fn ($q, $v) => $q->where('journey_stage_id', $v))
            ->when($f['stage_key'] ?? null, fn ($q, $v) => $q->whereHas('stage', fn ($s) => $s->where('key', $v)))
            ->when(($f['followup'] ?? null) === 'none', fn ($q) => $q->whereDoesntHave('followUps'))
            ->when($f['since'] ?? null, fn ($q, $v) => $q->where('first_visit_on', '>=', $v))
            ->when($f['household_id'] ?? null, fn ($q, $v) => $q->where('household_id', $v))
            ->when(trim($f['q'] ?? '') !== '', fn ($q) => self::searchWords($q, trim($f['q'])));
        $total = (clone $query)->count();
        $per = ($f['all'] ?? false) ? self::MOST : ($f['per_page'] ?? 50);
        $page = ($f['all'] ?? false) ? 1 : ($f['page'] ?? 1);
        $rows = $query->with('unit', 'stage', 'household')->orderBy('last_name')->orderBy('first_name')->orderBy('number')
            ->offset(($page - 1) * $per)->limit($per)->get();

        return response()->json(['rows' => $rows->map(fn (Member $m) => $this->row($m)), 'total' => $total, 'page' => $page, 'per_page' => $per]);
    }

    /** What the forms offer: assemblies where the person may add, stages, and the lists of choices. */
    public function choices(Request $request): JsonResponse
    {
        $me = $this->me($request);
        $authz = app(Authorizer::class);
        abort_unless($authz->holdsAnywhere($me, 'members.view'), 403, 'You may not see members.');
        $view = $authz->reach($me, 'members.view');
        $manage = $authz->reach($me, 'members.manage');
        $assemblies = ChurchUnit::query()->where('church_id', $me->church_id)->where('level', 'assembly')->whereIn('id', $view)->orderBy('name')->get();
        $stages = JourneyStage::query()->where('church_id', $me->church_id)->orderBy('position')->get();

        return response()->json([
            'assemblies' => $assemblies->map(fn ($u) => ['id' => $u->id, 'name' => $u->name, 'is_active' => $u->is_active, 'can_add' => $u->is_active && in_array($u->id, $manage, true)]),
            'places' => ChurchUnit::query()->where('church_id', $me->church_id)->whereIn('id', $view)->where('level', '!=', 'assembly')->orderBy('name')
                ->get()->map(fn ($u) => ['id' => $u->id, 'name' => $u->name, 'level' => $u->level]),
            'stages' => $stages->map(fn ($s) => ['id' => $s->id, 'key' => $s->key, 'name' => $s->name, 'is_active' => $s->is_active]),
            'statuses' => Member::STATUSES, 'genders' => Members::GENDERS, 'marital' => Members::MARITAL, 'household_roles' => Member::HOUSEHOLD_ROLES,
            'consents' => collect(Members::CONSENTS)->map(fn ($c, $k) => ['key' => $k, 'label' => $c[0], 'what' => $c[1]])->values(),
            'consent_how' => Members::CONSENT_HOW, 'follow_up_kinds' => FollowUp::KINDS,
            'can_manage_stages' => $authz->allows($me, 'members.manage'),
        ]);
    }

    public function show(Request $request, Members $members, string $id): JsonResponse
    {
        return response()->json($this->full($request, $this->member($request, $members, $id)));
    }

    public function store(Request $request, Members $members): JsonResponse
    {
        $data = $request->validate($this->detailRules(true) + ['unit_id' => 'required|uuid', 'stage_id' => 'required|uuid', 'reached_on' => 'nullable|date']
            + $this->householdRules() + ['follow_up' => 'nullable|array', 'follow_up.kind' => 'required_with:follow_up|string', 'follow_up.due_on' => 'nullable|date',
                'follow_up.assigned_to' => 'nullable|uuid']);
        $me = $this->me($request);
        $stage = JourneyStage::query()->where('church_id', $me->church_id)->findOrFail($data['stage_id']);
        $member = DB::transaction(function () use ($request, $members, $me, $data, $stage) {
            $member = $members->add($me, $this->unit($request, $data['unit_id']), $data, $stage, $data['household'] ?? null, $data['reached_on'] ?? null);
            if (! empty($data['follow_up'])) {
                app(FollowUpController::class)->give($request, $member, $data['follow_up']);
            }

            return $member;
        });

        return response()->json($this->full($request, $member->fresh()), 201);
    }

    public function update(Request $request, Members $members, string $id): JsonResponse
    {
        $data = $request->validate($this->detailRules(false) + $this->householdRules());
        $member = $this->member($request, $members, $id);
        $members->update($this->me($request), $member, collect($data)->only(Member::PERSONAL)->all(), $data['household'] ?? null);

        return response()->json($this->full($request, $member->fresh()));
    }

    public function stage(Request $request, Members $members, string $id): JsonResponse
    {
        $data = $request->validate(['stage_id' => 'required|uuid', 'on' => 'nullable|date']);
        $member = $this->member($request, $members, $id);
        $members->setStage($this->me($request), $member, JourneyStage::query()->where('church_id', $member->church_id)->findOrFail($data['stage_id']), $data['on'] ?? null);

        return response()->json($this->full($request, $member->fresh()));
    }

    public function status(Request $request, Members $members, string $id): JsonResponse
    {
        $data = $request->validate(['status' => 'required|string', 'on' => 'nullable|date', 'reason' => 'required|string|max:255']);
        $member = $this->member($request, $members, $id);
        $members->setStatus($this->me($request), $member, $data['status'], $data['on'] ?? null, $data['reason']);

        return response()->json($this->full($request, $member->fresh()));
    }

    public function transfer(Request $request, Members $members, string $id): JsonResponse
    {
        $data = $request->validate(['unit_id' => 'required|uuid', 'reason' => 'required|string|max:255']);
        $member = $this->member($request, $members, $id);
        $members->transfer($this->me($request), $member, $this->unit($request, $data['unit_id']), $data['reason']);

        return response()->json($this->full($request, $member->fresh()));
    }

    public function consent(Request $request, Members $members, string $id): JsonResponse
    {
        $data = $request->validate(['purpose' => 'required|string', 'granted' => 'required|boolean', 'how' => 'required|string', 'note' => 'nullable|string|max:500']);
        $member = $this->member($request, $members, $id);
        $members->recordConsent($this->me($request), $member, $data['purpose'], $data['granted'], $data['how'], $data['note'] ?? null);

        return response()->json($this->full($request, $member->fresh()));
    }

    public function erase(Request $request, Members $members, string $id): JsonResponse
    {
        $data = $request->validate(['reason' => 'required|string|max:255', 'confirm' => 'required|string']);
        $member = $this->member($request, $members, $id);
        abort_unless(mb_strtolower(trim($data['confirm'])) === mb_strtolower($member->reference()), 422, 'Type the member number ('.$member->reference().') to confirm.');
        $members->erase($this->me($request), $member, $data['reason']);

        return response()->json($this->full($request, $member->fresh()));
    }

    /** Everything the church holds on the person, for them (Act 843, right of access). Written to the audit trail. */
    public function data(Request $request, Members $members, string $id): Response
    {
        $member = $this->member($request, $members, $id);
        abort_unless($members->mayChange($this->me($request), $member), 403, 'You may not do that here.');
        $all = $this->full($request, $member) + ['exported_at' => now()->toIso8601String(), 'church' => $this->me($request)->church->name];
        DB::transaction(fn () => app(AuditLog::class)->recordRef($this->me($request)->actor(), 'member.data_exported', 'member', $member->id));

        return response(json_encode($all, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 200, [
            'Content-Type' => 'application/json; charset=UTF-8', 'Cache-Control' => 'no-store',
            'Content-Disposition' => 'attachment; filename="'.$member->reference().'-data.json"',
        ]);
    }

    public function photo(Request $request, Members $members, string $id): Response
    {
        $me = $this->me($request);
        $member = Member::query()->where('church_id', $me->church_id)->find($id);
        // The children's desk sees the photos of the children and of those who collect them.
        abort_unless($member && ($members->mayView($me, $member) || app(Authorizer::class)->allows($me, 'attendance.record', $member->unit)), 404);
        abort_unless($member->photo_path && Storage::disk('local')->exists($member->photo_path), 404);

        return ChildrenController::photo($member->photo_path);
    }

    public function setPhoto(Request $request, Members $members, string $id): JsonResponse
    {
        $request->validate(['photo' => 'required|file|max:2048']);
        $member = $this->member($request, $members, $id);
        $members->setPhoto($this->me($request), $member, $request->file('photo'));

        return response()->json($this->full($request, $member->fresh()));
    }

    public function removePhoto(Request $request, Members $members, string $id): JsonResponse
    {
        $member = $this->member($request, $members, $id);
        $members->removePhoto($this->me($request), $member);

        return response()->json($this->full($request, $member->fresh()));
    }

    /** The member card: name, number, assembly and a QR code to scan at check-in. replace=1 makes a new code (lost card). */
    public function card(Request $request, Members $members, CheckIns $checkIns, string $id): JsonResponse
    {
        $member = $this->member($request, $members, $id);
        $code = $checkIns->cardCode($this->me($request), $member, $request->boolean('replace'));
        $svg = (new Writer(new ImageRenderer(new RendererStyle(240, 1), new SvgImageBackEnd)))->writeString(CheckIns::CARD_PREFIX.$code);

        return response()->json(['name' => $member->name(), 'reference' => $member->reference(), 'assembly' => $member->unit->name,
            'church' => $this->me($request)->church->name, 'photo' => $member->photo_path ? "/api/members/{$member->id}/photo" : null,
            'qr' => 'data:image/svg+xml;base64,'.base64_encode($svg)]);
    }

    /** Possible duplicates while adding someone. */
    public function similar(Request $request, Members $members): JsonResponse
    {
        $data = $request->validate(['first_name' => 'required|string|max:100', 'last_name' => 'required|string|max:100', 'phone' => 'nullable|string|max:30',
            'except' => 'nullable|uuid']);

        return response()->json($members->similar($this->me($request), $data['first_name'], $data['last_name'], $data['phone'] ?? null, $data['except'] ?? null)
            ->map(fn (Member $m) => $this->row($m))->values());
    }

    public function households(Request $request): JsonResponse
    {
        $me = $this->me($request);
        $data = $request->validate(['unit_id' => 'required|uuid', 'q' => 'nullable|string|max:100']);
        $unit = $this->unit($request, $data['unit_id']);
        $this->must($request, 'members.view', $unit);
        $like = '%'.addcslashes(mb_strtolower(trim($data['q'] ?? '')), '%_\\').'%';

        return response()->json(Household::query()->where('church_id', $me->church_id)->where('unit_id', $unit->id)
            ->whereRaw('lower(name) like ?', [$like])->withCount(['members' => fn ($q) => $q->where('status', 'active')])->orderBy('name')->limit(50)->get()
            ->map(fn (Household $h) => ['id' => $h->id, 'name' => $h->name, 'address' => $h->address, 'phone' => $h->phone, 'members' => $h->members_count]));
    }

    public function updateHousehold(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['name' => 'required|string|max:150', 'address' => 'nullable|string|max:500', 'phone' => 'nullable|string|max:30']);
        $household = Household::query()->where('church_id', $this->me($request)->church_id)->findOrFail($id);
        $h = app(Households::class)->update($this->me($request), $household, $data['name'], $data['address'] ?? null, $data['phone'] ?? null);

        return response()->json(['id' => $h->id, 'name' => $h->name, 'address' => $h->address, 'phone' => $h->phone]);
    }

    /** A member the person may see, or 404 (never "exists but not yours"). */
    private function member(Request $request, Members $members, string $id): Member
    {
        $member = Member::query()->where('church_id', $this->me($request)->church_id)->find($id);
        abort_unless($member && $members->mayView($this->me($request), $member), 404);

        return $member;
    }

    /** The place chosen, with every place under it. @return list<string> */
    private function under(Request $request, string $id): array
    {
        return self::placesUnder($this->unit($request, $id));
    }

    /** @return list<string> */
    public static function placesUnder(ChurchUnit $root): array
    {
        $children = ChurchUnit::query()->where('church_id', $root->church_id)->whereNotNull('parent_id')->get(['id', 'parent_id'])->groupBy('parent_id');
        $out = [];
        for ($queue = [$root->id]; $queue !== [];) {
            $u = array_pop($queue);
            $out[] = $u;
            array_push($queue, ...($children[$u] ?? collect())->pluck('id')->all());
        }

        return $out;
    }

    /** Each word in a name or e-mail, or a member number (M42, 42), or a phone number's digits. */
    public static function searchWords($query, string $q): void
    {
        $query->where(function ($w) use ($q) {
            foreach (preg_split('/\s+/', mb_strtolower($q)) as $word) {
                $like = '%'.addcslashes($word, '%_\\').'%';
                $w->where(fn ($x) => $x->whereRaw('lower(first_name) like ?', [$like])->orWhereRaw('lower(last_name) like ?', [$like])
                    ->orWhereRaw('lower(coalesce(other_names, \'\')) like ?', [$like])->orWhereRaw('lower(coalesce(email, \'\')) like ?', [$like]));
            }
            if (preg_match('/^m?0*(\d+)$/i', $q, $n)) {
                $w->orWhere('number', (int) $n[1]);
            }
            $digits = preg_replace('/\D/', '', $q);
            if (strlen($digits) >= 6) {
                $w->orWhereRaw("regexp_replace(coalesce(phone, ''), '[^0-9]', '', 'g') like ?", ['%'.substr($digits, -9).'%']);
            }
        });
    }

    private function row(Member $m): array
    {
        return [
            'id' => $m->id, 'reference' => $m->reference(), 'name' => $m->name(), 'first_name' => $m->first_name, 'last_name' => $m->last_name,
            'other_names' => $m->other_names, 'gender' => $m->gender, 'date_of_birth' => $m->date_of_birth?->toDateString(), 'phone' => $m->phone, 'email' => $m->email,
            'unit' => ['id' => $m->unit->id, 'name' => $m->unit->name], 'stage' => $m->stage->only('id', 'key', 'name'),
            'household' => $m->household ? ['id' => $m->household->id, 'name' => $m->household->name, 'role' => $m->household_role] : null,
            'status' => $m->status, 'status_on' => $m->status_on?->toDateString(), 'first_visit_on' => $m->first_visit_on?->toDateString(),
        ];
    }

    private function full(Request $request, Member $m): array
    {
        $me = $this->me($request);
        $members = app(Members::class);
        $m->load('unit', 'stage', 'household');
        $housemates = $m->household ? $members->visible($me)->where('household_id', $m->household_id)->where('id', '!=', $m->id)
            ->with('unit', 'stage', 'household')->orderBy('first_name')->get()->map(fn ($x) => $this->row($x)) : [];
        $byId = fn (?string $id) => $id ? User::query()->whereKey($id)->value('name') : null;
        $mayChange = $members->mayChange($me, $m);
        $mayCare = app(Authorizer::class)->holdsAnywhere($me, 'care.view') || app(Authorizer::class)->holdsAnywhere($me, 'care.manage');

        return $this->row($m) + [
            'address' => $m->address, 'occupation' => $m->occupation, 'marital_status' => $m->marital_status, 'invited_by' => $m->invited_by,
            'erased_at' => $m->erased_at?->toIso8601String(), 'created_at' => $m->created_at?->toIso8601String(),
            'household_detail' => $m->household?->only('id', 'name', 'address', 'phone'),
            'housemates' => $housemates,
            'milestones' => $m->milestones()->with('stage', 'recorder')->orderByDesc('reached_on')->orderByDesc('created_at')->get()
                ->map(fn (MemberMilestone $x) => ['stage' => $x->stage->name, 'on' => $x->reached_on->toDateString(), 'by' => $x->recorder?->name]),
            'consents' => collect(Members::currentConsents($m))->map(fn (?MemberConsent $c, $purpose) => ['purpose' => $purpose, 'label' => Members::CONSENTS[$purpose][0],
                'granted' => $c?->granted, 'how' => $c?->how, 'on' => $c?->recorded_at?->toIso8601String()])->values(),
            'consent_history' => $m->consents()->with('recorder')->orderByDesc('recorded_at')->get()->map(fn (MemberConsent $c) => ['purpose' => $c->purpose,
                'granted' => $c->granted, 'how' => $c->how, 'note' => $c->note, 'on' => $c->recorded_at->toIso8601String(), 'by' => $c->recorder?->name]),
            'follow_ups' => $m->followUps()->with('assignee')->orderByDesc('due_on')->get()->map(fn (FollowUp $f) => [
                'id' => $f->id, 'kind' => $f->kind, 'due_on' => $f->due_on->toDateString(), 'status' => $f->status, 'assignee' => $f->assignee?->only('id', 'name'),
                'outcome' => $mayChange || $f->assigned_to === $me->id ? $f->outcome : null, 'done_at' => $f->done_at?->toIso8601String(), 'done_by' => $byId($f->done_by),
                'can_close' => $f->status === 'open' && ($mayChange || $f->assigned_to === $me->id)]),
            'allergies' => $m->allergies, 'care_notes' => $m->care_notes, 'photo' => $m->photo_path ? "/api/members/{$m->id}/photo" : null,
            'has_card' => $m->card_code !== null,
            'is_child' => $m->age() !== null ? $m->age() < ChildrenController::CHILD_AGE : $m->household_role === 'child',
            'collectors' => ChildrenController::collectorRows($m),
            'attendance' => $m->attendances()->whereNull('removed_at')->join('services', 'services.id', '=', 'attendances.service_id')
                ->orderByDesc('services.held_on')->limit(10)->get(['services.id as service_id', 'services.name', 'services.held_on', 'attendances.how'])
                ->map(fn ($a) => ['service_id' => $a->service_id, 'name' => $a->name, 'held_on' => substr((string) $a->held_on, 0, 10), 'how' => $a->how]),
            // Their groups and ministries now, where the person may see them.
            'groups' => $m->groupMemberships()->whereNull('left_on')->with('group.unit')->get()
                ->filter(fn ($g) => app(Groups::class)->mayView($me, $g->group))->map(fn ($g) => ['id' => $g->group_id, 'name' => $g->group->name,
                    'role' => GroupMember::ROLES[$g->role], 'since' => $g->joined_on->toDateString()])->values(),
            'ministries' => $m->departmentMemberships()->whereNull('left_on')->with('department')->get()
                ->map(fn ($d) => ['id' => $d->department_id, 'name' => $d->department->name, 'role' => GroupMember::ROLES[$d->role], 'since' => $d->joined_on->toDateString()]),
            // Pastoral care about them, only for those with the need to know (the cases they may see), never more.
            'care' => $mayCare ? app(Cases::class)->visible($me)->where('member_id', $m->id)->with('unit', 'carers.user')->orderByDesc('number')->limit(20)->get()
                ->map(fn (CareCase $c) => CareController::row($c)) : null,
            'can' => ['card' => $m->status !== 'erased' && ($mayChange || app(Authorizer::class)->allows($me, 'attendance.record', $m->unit)),
                'care' => $m->status !== 'erased' && collect(['care.view', 'care.manage'])->contains(fn ($p) => app(Authorizer::class)->allows($me, $p, $m->unit)),
                'collectors' => app(Children::class)->mayKeepCollectors($me, $m),
                'giving' => app(Authorizer::class)->allows($me, 'giving.view', $m->unit),
                'record_giving' => $m->status !== 'erased' && app(Authorizer::class)->allows($me, 'giving.record', $m->unit),
                'change' => $mayChange, 'erase' => $m->status !== 'erased' && app(Authorizer::class)->allows($me, 'members.erase', $m->unit)],
        ];
    }

    private function detailRules(bool $creating): array
    {
        $name = ($creating ? 'required' : 'sometimes').'|string|max:100';

        return ['first_name' => $name, 'last_name' => $name, 'other_names' => 'nullable|string|max:100', 'gender' => 'nullable|string|max:10',
            'date_of_birth' => 'nullable|date', 'phone' => 'nullable|string|max:30', 'email' => 'nullable|string|max:255', 'address' => 'nullable|string|max:500',
            'occupation' => 'nullable|string|max:100', 'marital_status' => 'nullable|string|max:20', 'first_visit_on' => 'nullable|date',
            'invited_by' => 'nullable|string|max:150', 'allergies' => 'nullable|string|max:255', 'care_notes' => 'nullable|string|max:1000'];
    }

    private function householdRules(): array
    {
        return ['household' => 'nullable|array', 'household.id' => 'nullable|uuid', 'household.name' => 'nullable|string|max:150', 'household.role' => 'nullable|string|max:20'];
    }
}
