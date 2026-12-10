<?php

namespace App\Http\Controllers\Api;

use App\Domain\Attendance\CheckIns;
use App\Domain\Attendance\Children;
use App\Domain\Attendance\Services;
use App\Models\Attendance;
use App\Models\ChildCheckin;
use App\Models\ChurchUnit;
use App\Models\Member;
use App\Models\Service;
use App\Models\ServiceTime;
use App\Models\User;
use App\Security\Authorizer;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Services and check-in (part 2b): the regular service times, today's services, the list of services with their
 * figures, one service with who was there, and checking people in by card or by name.
 */
final class ServiceController
{
    use Concerns;

    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['from' => 'nullable|date', 'to' => 'nullable|date', 'unit_id' => 'nullable|uuid', 'status' => 'nullable|in:open,closed',
            'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:200', 'all' => 'nullable|boolean']);
        $query = $this->listed($request, $f);
        $total = (clone $query)->count();
        $per = ($f['all'] ?? false) ? 5000 : ($f['per_page'] ?? 50);
        $page = ($f['all'] ?? false) ? 1 : ($f['page'] ?? 1);
        $rows = $query->with('unit')->orderByDesc('held_on')->orderByDesc('starts_at')->offset(($page - 1) * $per)->limit($per)->get();

        return response()->json(['rows' => self::figures($rows), 'total' => $total, 'page' => $page, 'per_page' => $per]);
    }

    /** Services the person may see, filtered. @param array<string, mixed> $f */
    public function listed(Request $request, array $f): Builder
    {
        $me = $this->me($request);
        $authz = app(Authorizer::class);
        abort_unless($authz->holdsAnywhere($me, 'attendance.view') || $authz->holdsAnywhere($me, 'attendance.record'), 403, 'You may not see attendance.');
        $reach = array_values(array_unique([...$authz->reach($me, 'attendance.view'), ...$authz->reach($me, 'attendance.record')]));

        return Service::query()->where('church_id', $me->church_id)->whereIn('unit_id', $reach)
            ->when($f['unit_id'] ?? null, fn ($q, $v) => $q->whereIn('unit_id', $this->under($request, $v)))
            ->when($f['from'] ?? null, fn ($q, $v) => $q->whereDate('held_on', '>=', $v))
            ->when($f['to'] ?? null, fn ($q, $v) => $q->whereDate('held_on', '<=', $v))
            ->when($f['status'] ?? null, fn ($q, $v) => $q->where('status', $v));
    }

    /**
     * Each service with its figures: checked in (named), children, first-timers (first visit that day), headcounts.
     *
     * @param  iterable<Service>  $rows
     * @return list<array<string, mixed>>
     */
    public static function figures(iterable $rows): array
    {
        $rows = collect($rows);
        $ids = $rows->pluck('id');
        $in = Attendance::query()->whereIn('service_id', $ids)->whereNull('removed_at')->selectRaw('service_id, count(*) as n')->groupBy('service_id')->pluck('n', 'service_id');
        $kids = ChildCheckin::query()->whereIn('service_id', $ids)->selectRaw('service_id, count(*) as n')->groupBy('service_id')->pluck('n', 'service_id');
        $first = Attendance::query()->whereIn('attendances.service_id', $ids)->whereNull('attendances.removed_at')
            ->join('members', 'members.id', '=', 'attendances.member_id')->join('services', 'services.id', '=', 'attendances.service_id')
            ->whereColumn('members.first_visit_on', 'services.held_on')->selectRaw('attendances.service_id, count(*) as n')->groupBy('attendances.service_id')->pluck('n', 'service_id');

        return $rows->map(fn (Service $s) => [
            'id' => $s->id, 'name' => $s->name, 'held_on' => $s->held_on->toDateString(), 'starts_at' => $s->starts_at, 'status' => $s->status,
            'unit' => ['id' => $s->unit->id, 'name' => $s->unit->name], 'has_children' => $s->has_children,
            'checked_in' => (int) ($in[$s->id] ?? 0), 'children' => (int) ($kids[$s->id] ?? 0), 'first_timers' => (int) ($first[$s->id] ?? 0),
            'headcount_adults' => $s->headcount_adults, 'headcount_children' => $s->headcount_children,
            'headcount' => $s->headcount_adults === null && $s->headcount_children === null ? null : (int) $s->headcount_adults + (int) $s->headcount_children,
        ])->values()->all();
    }

    /** For the check-in desks: services open now, and today's regular times not started yet, where the person records. */
    public function today(Request $request): JsonResponse
    {
        $me = $this->me($request);
        $reach = app(Authorizer::class)->reach($me, 'attendance.record');
        abort_if($reach === [], 403, 'You may not record attendance.');
        $today = CarbonImmutable::today();
        $open = Service::query()->where('church_id', $me->church_id)->whereIn('unit_id', $reach)->where('status', 'open')
            ->whereDate('held_on', '>=', $today->subDays(7))->whereDate('held_on', '<=', $today)->with('unit')->orderByDesc('held_on')->orderBy('starts_at')->get();
        $started = $open->pluck('service_time_id')->filter()->all();
        $times = ServiceTime::query()->where('church_id', $me->church_id)->whereIn('unit_id', $reach)->where('is_active', true)
            ->where('weekday', $today->dayOfWeek)->whereNotIn('id', $started)
            ->whereDoesntHave('unit', fn ($u) => $u->where('is_active', false))
            ->whereNotExists(fn ($q) => $q->from('services')->whereColumn('services.service_time_id', 'service_times.id')->whereDate('services.held_on', $today))
            ->with('unit')->orderBy('starts_at')->get();

        return response()->json([
            'open' => self::figures($open),
            'to_start' => $times->map(fn (ServiceTime $t) => ['id' => $t->id, 'name' => $t->name, 'starts_at' => $t->starts_at, 'has_children' => $t->has_children,
                'unit' => ['id' => $t->unit->id, 'name' => $t->unit->name]])->values(),
            'assemblies' => ChurchUnit::query()->where('church_id', $me->church_id)->where('level', 'assembly')->where('is_active', true)->whereIn('id', $reach)
                ->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $service = $this->service($request, $id);
        $me = $this->me($request);
        $services = app(Services::class);
        $recorder = fn (?string $uid) => $uid ? User::query()->whereKey($uid)->value('name') : null;
        $names = User::query()->whereIn('id', $service->attendances()->pluck('checked_in_by')->filter()->unique())->pluck('name', 'id');

        return response()->json(self::figures([$service])[0] + [
            'closed_at' => $service->closed_at?->toIso8601String(), 'closed_by' => $recorder($service->closed_by),
            'attendees' => $service->attendances()->with('member.stage')->orderByDesc('checked_in_at')->get()->map(fn (Attendance $a) => [
                'id' => $a->id, 'member' => ['id' => $a->member->id, 'name' => $a->member->name(), 'reference' => $a->member->reference(), 'stage' => $a->member->stage->name,
                    'first_visit' => $a->member->first_visit_on?->toDateString() === $service->held_on->toDateString()],
                'how' => $a->how, 'at' => $a->checked_in_at->toIso8601String(), 'by' => $names[$a->checked_in_by] ?? null, 'removed' => $a->removed_at !== null,
            ]),
            'children_in' => ChildrenController::checkinRows($service->childCheckins()->with('child', 'room', 'broughtBy', 'collector.member')->orderBy('checked_in_at')->get()),
            'can' => ['record' => $services->mayRecord($me, $service), 'children' => $service->has_children && $services->mayRecord($me, $service)],
        ]);
    }

    public function store(Request $request, Services $services): JsonResponse
    {
        $data = $request->validate(['service_time_id' => 'nullable|uuid', 'unit_id' => 'required_without:service_time_id|nullable|uuid', 'name' => 'required_without:service_time_id|nullable|string|max:100',
            'on' => 'nullable|date', 'starts_at' => 'nullable|string|max:5', 'has_children' => 'nullable|boolean']);
        $me = $this->me($request);
        if ($data['service_time_id'] ?? null) {
            $time = ServiceTime::query()->where('church_id', $me->church_id)->findOrFail($data['service_time_id']);
            $service = $services->startFromTime($me, $time, $data['on'] ?? null);
        } else {
            $service = $services->start($me, $this->unit($request, $data['unit_id']), (string) $data['name'], $data['on'] ?? null, $data['starts_at'] ?? null, (bool) ($data['has_children'] ?? false));
        }

        return response()->json(['id' => $service->id], 201);
    }

    public function headcount(Request $request, Services $services, string $id): JsonResponse
    {
        $data = $request->validate(['adults' => 'nullable|integer|min:0', 'children' => 'nullable|integer|min:0']);
        $services->headcount($this->me($request), $this->service($request, $id), $data['adults'] ?? null, $data['children'] ?? null);

        return $this->show($request, $id);
    }

    public function close(Request $request, Services $services, string $id): JsonResponse
    {
        $services->close($this->me($request), $this->service($request, $id));

        return $this->show($request, $id);
    }

    public function reopen(Request $request, Services $services, string $id): JsonResponse
    {
        $data = $request->validate(['reason' => 'required|string|max:255']);
        $services->reopen($this->me($request), $this->service($request, $id), $data['reason']);

        return $this->show($request, $id);
    }

    /** Check one person in: by their card's code, or by choosing them. Says so (not an error) when they already are. */
    public function checkIn(Request $request, CheckIns $checkIns, string $id): JsonResponse
    {
        $data = $request->validate(['member_id' => 'required_without:card|nullable|uuid', 'card' => 'required_without:member_id|nullable|string|max:60']);
        $me = $this->me($request);
        $service = $this->service($request, $id);
        if ($data['card'] ?? null) {
            [$a, $already, $member] = $checkIns->byCard($me, $service, $data['card']);
        } else {
            $member = Member::query()->where('church_id', $me->church_id)->findOrFail($data['member_id']);
            [$a, $already] = $checkIns->byName($me, $service, $member);
        }

        return response()->json(['id' => $a->id, 'already' => $already, 'at' => $a->checked_in_at->toIso8601String(),
            'member' => ['id' => $member->id, 'name' => $member->name(), 'reference' => $member->reference()]], $already ? 200 : 201);
    }

    public function removeAttendance(Request $request, CheckIns $checkIns, string $id): JsonResponse
    {
        $data = $request->validate(['reason' => 'required|string|max:255']);
        $a = Attendance::query()->where('church_id', $this->me($request)->church_id)->findOrFail($id);
        $this->service($request, $a->service_id);
        $checkIns->remove($this->me($request), $a, $data['reason']);

        return response()->json(['ok' => true]);
    }

    /** People to check in by name: at the assemblies where the person records attendance, the service's own first. */
    public function people(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['q' => 'required|string|min:2|max:100']);
        $me = $this->me($request);
        $service = $this->service($request, $id);
        $reach = app(Authorizer::class)->reach($me, 'attendance.record');
        $in = $service->attendances()->whereNull('removed_at')->pluck('member_id')->flip();
        $query = Member::query()->where('church_id', $me->church_id)->whereIn('unit_id', $reach)->where('status', 'active');
        MemberController::searchWords($query, trim($data['q']));
        $rows = $query->with('unit', 'stage', 'household')
            ->orderByRaw('case when unit_id = ? then 0 else 1 end', [$service->unit_id])->orderBy('last_name')->orderBy('first_name')->limit(20)->get();

        return response()->json($rows->map(fn (Member $m) => ['id' => $m->id, 'name' => $m->name(), 'reference' => $m->reference(), 'phone' => $m->phone,
            'unit' => $m->unit->name, 'stage' => $m->stage->name, 'household' => $m->household?->name, 'age' => $m->age(), 'checked_in' => isset($in[$m->id])])->values());
    }

    public function times(Request $request): JsonResponse
    {
        $me = $this->me($request);
        $authz = app(Authorizer::class);
        $reach = array_values(array_unique([...$authz->reach($me, 'attendance.view'), ...$authz->reach($me, 'attendance.record')]));
        $record = $authz->reach($me, 'attendance.record');

        return response()->json(ServiceTime::query()->where('church_id', $me->church_id)->whereIn('unit_id', $reach)->with('unit')
            ->orderBy('weekday')->orderBy('starts_at')->get()->map(fn (ServiceTime $t) => ['id' => $t->id, 'name' => $t->name, 'weekday' => $t->weekday,
                'day' => ServiceTime::WEEKDAYS[$t->weekday], 'starts_at' => $t->starts_at, 'has_children' => $t->has_children, 'is_active' => $t->is_active,
                'unit' => ['id' => $t->unit->id, 'name' => $t->unit->name], 'can_change' => in_array($t->unit_id, $record, true)]));
    }

    public function storeTime(Request $request, Services $services): JsonResponse
    {
        $data = $this->timeData($request, true);
        $t = $services->addTime($this->me($request), $this->unit($request, $data['unit_id']), $data['name'], (int) $data['weekday'], $data['starts_at'], (bool) ($data['has_children'] ?? false));

        return response()->json(['id' => $t->id], 201);
    }

    public function updateTime(Request $request, Services $services, string $id): JsonResponse
    {
        $data = $this->timeData($request, false);
        $services->updateTime($this->me($request), $this->time($request, $id), $data['name'], (int) $data['weekday'], $data['starts_at'], (bool) ($data['has_children'] ?? false));

        return response()->json(['ok' => true]);
    }

    public function closeTime(Request $request, Services $services, string $id): JsonResponse
    {
        $services->setTimeActive($this->me($request), $this->time($request, $id), false, (string) $request->validate(['reason' => 'required|string|max:255'])['reason']);

        return response()->json(['ok' => true]);
    }

    public function reopenTime(Request $request, Services $services, string $id): JsonResponse
    {
        $services->setTimeActive($this->me($request), $this->time($request, $id), true, (string) $request->validate(['reason' => 'required|string|max:255'])['reason']);

        return response()->json(['ok' => true]);
    }

    /** Active members not checked in for some weeks, who had been before: someone to call. reports.view and members.view. */
    public function absent(Request $request): JsonResponse
    {
        $f = $request->validate(['weeks' => 'nullable|integer|min:1|max:52', 'unit_id' => 'nullable|uuid']);
        $me = $this->me($request);
        $authz = app(Authorizer::class);
        abort_unless($authz->holdsAnywhere($me, 'reports.view'), 403, 'You may not see reports.');
        $reach = array_values(array_intersect($authz->reach($me, 'reports.view'), $authz->reach($me, 'members.view')));
        $weeks = $f['weeks'] ?? 3;
        $since = CarbonImmutable::today()->subWeeks($weeks)->toDateString();
        // Only assemblies that recorded attendance in that time: elsewhere nobody's absence means anything.
        $recording = Service::query()->where('church_id', $me->church_id)->whereDate('held_on', '>=', $since)->distinct()->pluck('unit_id')->all();
        $units = array_values(array_intersect($reach, $recording, ($f['unit_id'] ?? null) ? $this->under($request, $f['unit_id']) : $reach));
        $last = Attendance::query()->whereNull('removed_at')->join('services', 'services.id', '=', 'attendances.service_id')
            ->selectRaw('attendances.member_id, max(services.held_on) as last_seen')->groupBy('attendances.member_id');
        $rows = Member::query()->where('members.church_id', $me->church_id)->whereIn('members.unit_id', $units)->where('members.status', 'active')
            ->joinSub($last, 'seen', 'seen.member_id', '=', 'members.id')->where('seen.last_seen', '<', $since)
            ->with('unit', 'stage')->orderBy('seen.last_seen', 'desc')->limit(500)->get(['members.*', 'seen.last_seen']);

        return response()->json(['weeks' => $weeks, 'rows' => $rows->map(fn (Member $m) => ['id' => $m->id, 'name' => $m->name(), 'reference' => $m->reference(),
            'phone' => $m->phone, 'unit' => $m->unit->name, 'stage' => $m->stage->name, 'last_seen' => (string) $m->getAttribute('last_seen')])->values()]);
    }

    /** @return array<string, mixed> */
    private function timeData(Request $request, bool $creating): array
    {
        return $request->validate(($creating ? ['unit_id' => 'required|uuid'] : []) + ['name' => 'required|string|max:100', 'weekday' => 'required|integer|min:0|max:6',
            'starts_at' => 'required|string|max:5', 'has_children' => 'nullable|boolean']);
    }

    private function time(Request $request, string $id): ServiceTime
    {
        return ServiceTime::query()->where('church_id', $this->me($request)->church_id)->findOrFail($id);
    }

    /** A service the person may see, or 404. */
    private function service(Request $request, string $id): Service
    {
        $service = Service::query()->where('church_id', $this->me($request)->church_id)->find($id);
        abort_unless($service && app(Services::class)->mayView($this->me($request), $service), 404);

        return $service;
    }

    /** @return list<string> */
    private function under(Request $request, string $id): array
    {
        return MemberController::placesUnder($this->unit($request, $id));
    }
}
