<?php

namespace App\Http\Controllers\Api;

use App\Domain\Planning\Rotas;
use App\Domain\Planning\ServicePlans;
use App\Models\ChurchUnit;
use App\Models\Department;
use App\Models\Member;
use App\Models\Rota;
use App\Models\RotaSlot;
use App\Models\ServicePlan;
use App\Models\ServicePlanItem;
use App\Models\ServiceTime;
use App\Models\Song;
use App\Security\Authorizer;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Service planning and ministry rotas (part 5b): plans and their order of service, the song library, rotas. */
final class PlanningController
{
    use Concerns;

    // ---- Service plans ----

    public function plans(Request $request, ServicePlans $plans): JsonResponse
    {
        $me = $this->me($request);
        $f = $request->validate(['when' => 'nullable|in:upcoming,past', 'unit_id' => 'nullable|uuid', 'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:200']);
        $past = ($f['when'] ?? 'upcoming') === 'past';
        $manage = app(Authorizer::class)->reach($me, 'events.manage');
        $query = ServicePlan::query()->where('church_id', $me->church_id)->whereIn('unit_id', $plans->readable($me))
            ->when($past, fn ($q) => $q->whereDate('held_on', '<', today()), fn ($q) => $q->whereDate('held_on', '>=', today()))
            ->when($f['unit_id'] ?? null, fn ($q, $v) => $q->where('unit_id', $v));
        $total = (clone $query)->count();
        $per = $f['per_page'] ?? 50;
        $page = $f['page'] ?? 1;
        $rows = $query->with('unit')->withCount('items')->orderBy('held_on', $past ? 'desc' : 'asc')->orderBy('starts_at')
            ->offset(($page - 1) * $per)->limit($per)->get();

        return response()->json(['rows' => $rows->map(fn (ServicePlan $p) => self::plan($p) + ['items' => $p->items_count,
            'can_manage' => in_array($p->unit_id, $manage, true)]), 'total' => $total, 'page' => $page, 'per_page' => $per,
            'can_plan' => $this->assembliesFor($request, 'events.manage')->isNotEmpty()]);
    }

    /** Where the person may plan services, with each assembly's regular services. */
    public function planOptions(Request $request): JsonResponse
    {
        $units = $this->assembliesFor($request, 'events.manage');
        $times = ServiceTime::query()->whereIn('unit_id', $units->pluck('id'))->where('is_active', true)->orderBy('weekday')->orderBy('starts_at')->get()->groupBy('unit_id');

        return response()->json(['assemblies' => $units->map(fn (ChurchUnit $u) => ['id' => $u->id, 'name' => $u->name,
            'times' => ($times[$u->id] ?? collect())->map(fn (ServiceTime $t) => ['id' => $t->id, 'name' => $t->name, 'weekday' => $t->weekday,
                'starts_at' => $t->starts_at])->values()]), 'weekdays' => ServiceTime::WEEKDAYS]);
    }

    public function storePlan(Request $request, ServicePlans $plans): JsonResponse
    {
        $d = $request->validate(['unit_id' => 'required|uuid', 'held_on' => 'required|date', 'service_time_id' => 'nullable|uuid',
            'title' => 'nullable|string|max:100', 'starts_at' => 'nullable|string|max:5']);
        $unit = $this->unit($request, $d['unit_id']);
        $time = ($d['service_time_id'] ?? null) ? ServiceTime::query()->where('unit_id', $unit->id)->findOrFail($d['service_time_id']) : null;
        $plan = $plans->plan($this->me($request), $unit, $d['held_on'], $time, $d['title'] ?? null, $d['starts_at'] ?? null);

        return response()->json(['id' => $plan->id], 201);
    }

    public function showPlan(Request $request, ServicePlans $plans, string $id): JsonResponse
    {
        $me = $this->me($request);
        $plan = $this->planOf($request, $plans, $id);
        $items = $plan->items()->with('song', 'member')->get();
        $serving = RotaSlot::query()->whereDate('on', $plan->held_on)->whereHas('rota', fn ($r) => $r->where('unit_id', $plan->unit_id))
            ->with('rota', 'member')->get()->sortBy(fn (RotaSlot $s) => $s->rota->name.'|'.$s->member->name())->values();
        $previous = $plans->mayManage($me, $plan) && $items->isEmpty() ? $plans->previous($plan) : null;

        return response()->json(self::plan($plan) + ['theme' => $plan->theme, 'readings' => $plan->readings, 'notes' => $plan->notes,
            'items' => $items->map(fn (ServicePlanItem $i) => ['id' => $i->id, 'position' => $i->position, 'kind' => $i->kind, 'kind_label' => ServicePlanItem::KINDS[$i->kind],
                'title' => $i->title, 'song' => $i->song ? ['id' => $i->song->id, 'title' => $i->song->title, 'key' => $i->song->song_key] : null,
                'member' => $i->member ? ['id' => $i->member->id, 'name' => $i->member->name()] : null, 'led_by' => $i->led_by,
                'minutes' => $i->minutes, 'notes' => $i->notes]),
            'serving' => $serving->map(fn (RotaSlot $s) => ['id' => $s->id, 'rota' => $s->rota->name, 'rota_id' => $s->rota_id,
                'member' => $s->member->name(), 'duty' => $s->duty, 'status' => $s->status]),
            'previous' => $previous ? ['id' => $previous->id, 'title' => $previous->title, 'held_on' => $previous->held_on->toDateString()] : null,
            'kinds' => ServicePlanItem::KINDS, 'can' => ['manage' => $plans->mayManage($me, $plan)]]);
    }

    public function updatePlan(Request $request, ServicePlans $plans, string $id): JsonResponse
    {
        $d = $request->validate(['title' => 'required|string|max:100', 'starts_at' => 'nullable|string|max:5', 'theme' => 'nullable|string|max:200',
            'readings' => 'nullable|string|max:200', 'notes' => 'nullable|string|max:3000', 'status' => 'required|in:draft,ready']);
        $plans->update($this->me($request), $this->planOf($request, $plans, $id), $d);

        return response()->json(['ok' => true]);
    }

    public function removePlan(Request $request, ServicePlans $plans, string $id): JsonResponse
    {
        $plans->remove($this->me($request), $this->planOf($request, $plans, $id), (string) $request->validate(['reason' => 'required|string|max:255'])['reason']);

        return response()->json(['ok' => true]);
    }

    public function copyPlan(Request $request, ServicePlans $plans, string $id): JsonResponse
    {
        $from = $this->planOf($request, $plans, (string) $request->validate(['from_id' => 'required|uuid'])['from_id']);
        $plans->copyFrom($this->me($request), $this->planOf($request, $plans, $id), $from);

        return response()->json(['ok' => true]);
    }

    public function addItem(Request $request, ServicePlans $plans, string $id): JsonResponse
    {
        $item = $plans->addItem($this->me($request), $this->planOf($request, $plans, $id), $this->itemData($request));

        return response()->json(['id' => $item->id], 201);
    }

    public function updateItem(Request $request, ServicePlans $plans, string $id): JsonResponse
    {
        $plans->updateItem($this->me($request), $this->itemOf($request, $plans, $id), $this->itemData($request));

        return response()->json(['ok' => true]);
    }

    public function removeItem(Request $request, ServicePlans $plans, string $id): JsonResponse
    {
        $plans->removeItem($this->me($request), $this->itemOf($request, $plans, $id));

        return response()->json(['ok' => true]);
    }

    public function moveItem(Request $request, ServicePlans $plans, string $id): JsonResponse
    {
        $plans->move($this->me($request), $this->itemOf($request, $plans, $id), (int) $request->validate(['by' => 'required|in:-1,1'])['by']);

        return response()->json(['ok' => true]);
    }

    /** Members who may lead a part: active members of the church (a preacher may come from another assembly). */
    public function planPeople(Request $request, ServicePlans $plans, string $id): JsonResponse
    {
        $plan = $this->planOf($request, $plans, $id);
        abort_unless($plans->mayManage($this->me($request), $plan), 403, 'You may not do that here.');

        return response()->json($this->people($request, Member::query()->where('church_id', $plan->church_id)));
    }

    // ---- Songs ----

    public function songs(Request $request, ServicePlans $plans): JsonResponse
    {
        $me = $this->me($request);
        abort_if($plans->readable($me) === [] && ! $plans->mayKeepSongs($me), 403, 'You may not do that here.');
        $f = $request->validate(['q' => 'nullable|string|max:100', 'all' => 'nullable|boolean']);
        $used = DB::table('service_plan_items')->join('service_plans', 'service_plans.id', '=', 'service_plan_items.service_plan_id')
            ->where('service_plans.church_id', $me->church_id)->whereNotNull('song_id')
            ->selectRaw('song_id, count(*) as n, max(held_on) as last')->groupBy('song_id')->get()->keyBy('song_id');
        $rows = Song::query()->where('church_id', $me->church_id)
            ->when(! ($f['all'] ?? false), fn ($q) => $q->where('is_active', true))
            ->when($f['q'] ?? null, fn ($q, $v) => $q->where(fn ($w) => $w->whereRaw('title ilike ?', ['%'.addcslashes($v, '%_\\').'%'])
                ->orWhereRaw('author ilike ?', ['%'.addcslashes($v, '%_\\').'%'])))
            ->orderBy('title')->limit(1000)->get();

        return response()->json(['rows' => $rows->map(fn (Song $s) => ['id' => $s->id, 'title' => $s->title, 'author' => $s->author, 'song_key' => $s->song_key,
            'language' => $s->language, 'notes' => $s->notes, 'is_active' => $s->is_active, 'has_lyrics' => (bool) $s->lyrics,
            'uses' => (int) ($used[$s->id]->n ?? 0), 'last_used' => isset($used[$s->id]) ? substr((string) $used[$s->id]->last, 0, 10) : null]),
            'can_keep' => $plans->mayKeepSongs($me)]);
    }

    public function song(Request $request, ServicePlans $plans, string $id): JsonResponse
    {
        $me = $this->me($request);
        abort_if($plans->readable($me) === [] && ! $plans->mayKeepSongs($me), 403, 'You may not do that here.');
        $s = Song::query()->where('church_id', $me->church_id)->findOrFail($id);

        return response()->json($s->only('id', 'title', 'author', 'song_key', 'language', 'lyrics', 'notes', 'is_active'));
    }

    public function saveSong(Request $request, ServicePlans $plans, ?string $id = null): JsonResponse
    {
        $me = $this->me($request);
        $d = $request->validate(['title' => 'required|string|max:150', 'author' => 'nullable|string|max:150', 'song_key' => 'nullable|string|max:10',
            'language' => 'nullable|string|max:40', 'lyrics' => 'nullable|string|max:20000', 'notes' => 'nullable|string|max:255', 'is_active' => 'nullable|boolean']);
        $song = $plans->saveSong($me, $id ? Song::query()->where('church_id', $me->church_id)->findOrFail($id) : null, $d);

        return response()->json(['id' => $song->id], $id ? 200 : 201);
    }

    // ---- Rotas ----

    public function rotas(Request $request, Rotas $rotas): JsonResponse
    {
        $me = $this->me($request);
        $f = $request->validate(['unit_id' => 'nullable|uuid', 'closed' => 'nullable|boolean']);
        $all = Rota::query()->where('church_id', $me->church_id)->when($f['unit_id'] ?? null, fn ($q, $v) => $q->where('unit_id', $v))
            ->where('is_active', ! ($f['closed'] ?? false))->with('unit', 'department')->withCount('team')->orderBy('name')->get()
            ->filter(fn (Rota $r) => $rotas->mayView($me, $r))->values();
        $next = RotaSlot::query()->whereIn('rota_id', $all->pluck('id'))->whereDate('on', '>=', today())->where('status', '!=', 'declined')
            ->with('member')->orderBy('on')->get()->groupBy('rota_id');

        return response()->json(['rows' => $all->map(function (Rota $r) use ($next, $rotas, $me) {
            $mine = $next[$r->id] ?? collect();
            $day = $mine->first()?->on;

            return self::rota($r) + ['team' => $r->team_count, 'next_on' => $day?->toDateString(),
                'next' => $day ? $mine->filter(fn ($s) => $s->on->equalTo($day))->map(fn ($s) => $s->member->name())->values() : [],
                'can_manage' => $rotas->mayManage($me, $r)];
        }), 'can_add' => $this->assembliesFor($request, 'events.manage', true)->isNotEmpty()]);
    }

    public function rotaOptions(Request $request): JsonResponse
    {
        $me = $this->me($request);

        return response()->json(['assemblies' => $this->assembliesFor($request, 'events.manage', true)->map(fn (ChurchUnit $u) => $u->only('id', 'name')),
            'departments' => Department::query()->where('church_id', $me->church_id)->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'weekdays' => ServiceTime::WEEKDAYS]);
    }

    public function storeRota(Request $request, Rotas $rotas): JsonResponse
    {
        $me = $this->me($request);
        $d = $request->validate(['unit_id' => 'required|uuid', 'department_id' => 'nullable|uuid', 'name' => 'required|string|max:100',
            'weekday' => 'nullable|integer|min:0|max:6', 'per_day' => 'required|integer|min:1|max:50']);
        $dept = ($d['department_id'] ?? null) ? Department::query()->where('church_id', $me->church_id)->findOrFail($d['department_id']) : null;
        $rota = $rotas->add($me, $this->unit($request, $d['unit_id']), $dept, $d['name'], $d['weekday'] ?? null, (int) $d['per_day']);

        return response()->json(['id' => $rota->id], 201);
    }

    public function showRota(Request $request, Rotas $rotas, string $id): JsonResponse
    {
        $me = $this->me($request);
        $rota = $this->rotaOf($request, $rotas, $id);
        $from = CarbonImmutable::parse((string) ($request->validate(['from' => 'nullable|date'])['from'] ?? today()->toDateString()))->startOfDay();
        $slots = $rota->slots()->whereDate('on', '>=', $from)->whereDate('on', '<', $from->addWeeks(13))->with('member')->orderBy('on')->get();
        $served = $rota->slots()->where('status', '!=', 'declined')->whereDate('on', '<', today())
            ->selectRaw('member_id, count(*) as n, max("on") as last')->groupBy('member_id')->get()->keyBy('member_id');
        $team = $rota->team()->orderBy('last_name')->orderBy('first_name')->get();

        return response()->json(self::rota($rota) + [
            'team' => $team->map(fn (Member $m) => ['id' => $m->id, 'name' => $m->name(), 'reference' => $m->reference(), 'phone' => $m->phone,
                'active' => $m->status === 'active', 'served' => (int) ($served[$m->id]->n ?? 0), 'last' => isset($served[$m->id]) ? substr((string) $served[$m->id]->last, 0, 10) : null]),
            'days' => $slots->groupBy(fn (RotaSlot $s) => $s->on->toDateString())->map(fn ($day, $on) => ['on' => $on,
                'slots' => $day->map(fn (RotaSlot $s) => ['id' => $s->id, 'member' => ['id' => $s->member_id, 'name' => $s->member->name(), 'phone' => $s->member->phone],
                    'duty' => $s->duty, 'status' => $s->status])->values()])->values(),
            'from' => $from->toDateString(), 'statuses' => RotaSlot::STATUSES, 'weekdays' => ServiceTime::WEEKDAYS,
            'can' => ['manage' => $rotas->mayManage($me, $rota)]]);
    }

    public function updateRota(Request $request, Rotas $rotas, string $id): JsonResponse
    {
        $d = $request->validate(['name' => 'required|string|max:100', 'weekday' => 'nullable|integer|min:0|max:6', 'per_day' => 'required|integer|min:1|max:50',
            'is_active' => 'required|boolean']);
        $rotas->update($this->me($request), $this->rotaOf($request, $rotas, $id), $d['name'], $d['weekday'] ?? null, (int) $d['per_day'], (bool) $d['is_active']);

        return response()->json(['ok' => true]);
    }

    /** Active members of the rota's assembly, to put on the team or down for a day. */
    public function rotaPeople(Request $request, Rotas $rotas, string $id): JsonResponse
    {
        $rota = $this->rotaOf($request, $rotas, $id);
        abort_unless($rotas->mayManage($this->me($request), $rota), 403, 'You may not do that here.');

        return response()->json($this->people($request, Member::query()->where('unit_id', $rota->unit_id)));
    }

    public function addTeam(Request $request, Rotas $rotas, string $id): JsonResponse
    {
        $me = $this->me($request);
        $rota = $this->rotaOf($request, $rotas, $id);
        $d = $request->validate(['member_ids' => 'nullable|array|max:200', 'member_ids.*' => 'uuid', 'department' => 'nullable|boolean']);
        $n = ($d['department'] ?? false) ? $rotas->teamFromDepartment($me, $rota)
            : $rotas->addToTeam($me, $rota, Member::query()->where('church_id', $me->church_id)->whereIn('id', $d['member_ids'] ?? [])->get()->all());

        return response()->json(['added' => $n]);
    }

    public function removeTeam(Request $request, Rotas $rotas, string $id, string $member): JsonResponse
    {
        $me = $this->me($request);
        $rotas->removeFromTeam($me, $this->rotaOf($request, $rotas, $id), Member::query()->where('church_id', $me->church_id)->findOrFail($member));

        return response()->json(['ok' => true]);
    }

    public function assign(Request $request, Rotas $rotas, string $id): JsonResponse
    {
        $me = $this->me($request);
        $d = $request->validate(['member_id' => 'required|uuid', 'on' => 'required|date', 'duty' => 'nullable|string|max:60']);
        $slot = $rotas->assign($me, $this->rotaOf($request, $rotas, $id), Member::query()->where('church_id', $me->church_id)->findOrFail($d['member_id']),
            $d['on'], $d['duty'] ?? null);
        // Already serving elsewhere at the assembly that day: said, not refused (some serve twice).
        $also = RotaSlot::query()->whereKeyNot($slot->id)->where('member_id', $slot->member_id)->whereDate('on', $slot->on)
            ->whereHas('rota', fn ($r) => $r->where('unit_id', $slot->rota->unit_id))->with('rota')->get()->map(fn ($s) => $s->rota->name)->values();

        return response()->json(['id' => $slot->id, 'also' => $also], 201);
    }

    public function fill(Request $request, Rotas $rotas, string $id): JsonResponse
    {
        $d = $request->validate(['from' => 'required|date', 'weeks' => 'required|integer|min:1|max:26']);

        return response()->json(['added' => $rotas->fill($this->me($request), $this->rotaOf($request, $rotas, $id), $d['from'], (int) $d['weeks'])]);
    }

    public function slotStatus(Request $request, Rotas $rotas, string $id): JsonResponse
    {
        $rotas->setStatus($this->me($request), $this->slotOf($request, $rotas, $id), (string) $request->validate(['status' => 'required|string'])['status']);

        return response()->json(['ok' => true]);
    }

    public function removeSlot(Request $request, Rotas $rotas, string $id): JsonResponse
    {
        $rotas->remove($this->me($request), $this->slotOf($request, $rotas, $id));

        return response()->json(['ok' => true]);
    }

    // ---- Shared ----

    /** @return array<string, mixed> */
    public static function plan(ServicePlan $p): array
    {
        return ['id' => $p->id, 'held_on' => $p->held_on->toDateString(), 'starts_at' => $p->starts_at, 'title' => $p->title, 'unit' => $p->unit->only('id', 'name'),
            'status' => $p->status, 'theme' => $p->theme, 'service_time_id' => $p->service_time_id];
    }

    /** @return array<string, mixed> */
    public static function rota(Rota $r): array
    {
        return ['id' => $r->id, 'name' => $r->name, 'unit' => $r->unit->only('id', 'name'), 'department' => $r->department?->only('id', 'name'),
            'weekday' => $r->weekday, 'per_day' => $r->per_day, 'is_active' => $r->is_active];
    }

    /** Open assemblies where the person holds the permission (with $scoped, department-scoped roles count). */
    private function assembliesFor(Request $request, string $permission, bool $scoped = false)
    {
        $me = $this->me($request);

        return ChurchUnit::query()->where('church_id', $me->church_id)->where('level', 'assembly')->where('is_active', true)
            ->whereIn('id', app(Authorizer::class)->reach($me, $permission, $scoped))->orderBy('name')->get();
    }

    private function people(Request $request, $query): array
    {
        $q = (string) $request->validate(['q' => 'required|string|min:2|max:100'])['q'];

        $query->where('status', 'active');
        MemberController::searchWords($query, $q);

        return $query->with('unit')->orderBy('last_name')->limit(10)->get()
            ->map(fn (Member $m) => ['id' => $m->id, 'name' => $m->name(), 'reference' => $m->reference(), 'unit' => $m->unit->name])->all();
    }

    private function planOf(Request $request, ServicePlans $plans, string $id): ServicePlan
    {
        $plan = ServicePlan::query()->where('church_id', $this->me($request)->church_id)->with('unit')->findOrFail($id);
        abort_unless($plans->mayView($this->me($request), $plan), 404);

        return $plan;
    }

    private function itemOf(Request $request, ServicePlans $plans, string $id): ServicePlanItem
    {
        $item = ServicePlanItem::query()->findOrFail($id);
        $item->setRelation('plan', $this->planOf($request, $plans, $item->service_plan_id));

        return $item;
    }

    private function rotaOf(Request $request, Rotas $rotas, string $id): Rota
    {
        $rota = Rota::query()->where('church_id', $this->me($request)->church_id)->with('unit', 'department')->findOrFail($id);
        abort_unless($rotas->mayView($this->me($request), $rota), 404);

        return $rota;
    }

    private function slotOf(Request $request, Rotas $rotas, string $id): RotaSlot
    {
        $slot = RotaSlot::query()->where('church_id', $this->me($request)->church_id)->findOrFail($id);
        $slot->setRelation('rota', $this->rotaOf($request, $rotas, $slot->rota_id));

        return $slot;
    }

    /** @return array<string, mixed> */
    private function itemData(Request $request): array
    {
        return $request->validate(['kind' => 'required|string|max:12', 'title' => 'nullable|string|max:150', 'song_id' => 'nullable|uuid',
            'member_id' => 'nullable|uuid', 'led_by' => 'nullable|string|max:100', 'minutes' => 'nullable|integer|min:0|max:600', 'notes' => 'nullable|string|max:255']);
    }
}
