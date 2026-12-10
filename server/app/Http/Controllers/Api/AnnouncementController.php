<?php

namespace App\Http\Controllers\Api;

use App\Domain\Messages\Announcements;
use App\Models\Announcement;
use App\Models\ChurchUnit;
use App\Security\Authorizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Notices (part 6b): showing now, coming, past and drafts; writing, publishing, withdrawing; the notices for a place. */
final class AnnouncementController
{
    use Concerns;

    public function index(Request $request, Announcements $notices): JsonResponse
    {
        $me = $this->me($request);
        abort_unless($notices->mayRead($me), 403, 'You may not see notices.');
        $f = $request->validate(['when' => 'nullable|in:now,coming,past,drafts', 'q' => 'nullable|string|max:100', 'unit_id' => 'nullable|uuid',
            'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:200']);
        $today = today()->toDateString();
        $when = $f['when'] ?? 'now';
        $query = $notices->visible($me)
            ->when($when === 'drafts', fn ($q) => $q->where('status', 'draft'), fn ($q) => $q->where('status', 'published'))
            ->when($when === 'now', fn ($q) => $q->where('starts_on', '<=', $today)->where(fn ($w) => $w->whereNull('ends_on')->orWhere('ends_on', '>=', $today)))
            ->when($when === 'coming', fn ($q) => $q->where('starts_on', '>', $today))
            ->when($when === 'past', fn ($q) => $q->where('ends_on', '<', $today))
            ->when($f['unit_id'] ?? null, fn ($q, $v) => $q->whereIn('unit_id', app(Authorizer::class)->lineage($this->unit($request, $v))))
            ->when($f['q'] ?? null, function ($q, $v) {
                $like = '%'.addcslashes($v, '%_\\').'%';
                $q->where(fn ($w) => $w->whereRaw('title ilike ?', [$like])->orWhereRaw('body ilike ?', [$like]));
            });
        $total = (clone $query)->count();
        $per = $f['per_page'] ?? 50;
        $page = $f['page'] ?? 1;
        $manage = app(Authorizer::class)->reach($me, 'announcements.manage');
        $rows = $query->with('unit:id,name', 'creator:id,name')->orderByDesc('pinned')->orderBy('starts_on', $when === 'past' ? 'desc' : 'asc')
            ->orderBy('title')->offset(($page - 1) * $per)->limit($per)->get();

        return response()->json(['rows' => $rows->map(fn (Announcement $a) => self::row($a) + ['can_manage' => in_array($a->unit_id, $manage, true)]),
            'total' => $total, 'page' => $page, 'per_page' => $per, 'can_write' => $manage !== []]);
    }

    /** The places where the person may put notices up. */
    public function options(Request $request): JsonResponse
    {
        $me = $this->me($request);
        $ids = app(Authorizer::class)->reach($me, 'announcements.manage');

        return response()->json(['places' => ChurchUnit::query()->where('church_id', $me->church_id)->where('is_active', true)->whereIn('id', $ids)
            ->orderByRaw("case level when 'head_office' then 0 when 'area' then 1 when 'district' then 2 else 3 end")->orderBy('name')->get(['id', 'name'])]);
    }

    public function show(Request $request, Announcements $notices, string $id): JsonResponse
    {
        $a = $this->notice($request, $notices, $id);

        return response()->json(self::row($a) + ['can_manage' => $notices->mayManage($this->me($request), $a)]);
    }

    public function store(Request $request, Announcements $notices): JsonResponse
    {
        $d = $this->rules($request);
        $a = $notices->save($this->me($request), null, $this->unit($request, $d['unit_id']), $d);
        if ($d['publish'] ?? false) {
            $notices->publish($this->me($request), $a);
        }

        return response()->json(['id' => $a->id], 201);
    }

    public function update(Request $request, Announcements $notices, string $id): JsonResponse
    {
        $a = $this->notice($request, $notices, $id);
        abort_unless($notices->mayManage($this->me($request), $a), 403, 'You may not change this notice.');
        $d = $this->rules($request);
        $notices->save($this->me($request), $a, $this->unit($request, $d['unit_id']), $d);

        return response()->json(['id' => $a->id]);
    }

    public function publish(Request $request, Announcements $notices, string $id): JsonResponse
    {
        return response()->json(self::row($notices->publish($this->me($request), $this->notice($request, $notices, $id))));
    }

    public function withdraw(Request $request, Announcements $notices, string $id): JsonResponse
    {
        $reason = (string) $request->validate(['reason' => 'required|string|max:255'])['reason'];

        return response()->json(self::row($notices->withdraw($this->me($request), $this->notice($request, $notices, $id), $reason)));
    }

    /** The notices showing at a place on a day, for printing or reading out. */
    public function sheet(Request $request, Announcements $notices): JsonResponse
    {
        $me = $this->me($request);
        abort_unless($notices->mayRead($me), 403, 'You may not see notices.');
        $f = $request->validate(['unit_id' => 'required|uuid', 'day' => 'nullable|date']);
        $unit = $this->unit($request, $f['unit_id']);
        $day = $f['day'] ?? today()->toDateString();

        return response()->json(['place' => $unit->name, 'day' => $day, 'rows' => $notices->showingAt($unit, $day)->with('unit:id,name')
            ->orderByDesc('pinned')->orderBy('starts_on')->get()->map(fn (Announcement $a) => self::row($a))]);
    }

    private function notice(Request $request, Announcements $notices, string $id): Announcement
    {
        $a = $notices->visible($this->me($request))->with('unit:id,name', 'creator:id,name')->find($id);
        abort_unless($a !== null, 404, 'There is no such notice.');

        return $a;
    }

    /** @return array<string, mixed> */
    private function rules(Request $request): array
    {
        return $request->validate(['unit_id' => 'required|uuid', 'title' => 'required|string|max:150', 'body' => 'required|string|max:5000',
            'starts_on' => 'required|date', 'ends_on' => 'nullable|date', 'pinned' => 'nullable|boolean', 'publish' => 'nullable|boolean']);
    }

    /** @return array<string, mixed> */
    private static function row(Announcement $a): array
    {
        return ['id' => $a->id, 'title' => $a->title, 'body' => $a->body, 'starts_on' => $a->starts_on?->toDateString(), 'ends_on' => $a->ends_on?->toDateString(),
            'pinned' => $a->pinned, 'status' => $a->status, 'unit' => ['id' => $a->unit_id, 'name' => $a->unit?->name], 'by' => $a->creator?->name];
    }
}
