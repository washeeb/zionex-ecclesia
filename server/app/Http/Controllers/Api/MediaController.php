<?php

namespace App\Http\Controllers\Api;

use App\Domain\Media\Media;
use App\Domain\Media\Player;
use App\Models\ChurchUnit;
use App\Models\LiveStream;
use App\Models\Sermon;
use App\Models\SermonSeries;
use App\Security\Authorizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Sermons, series, live services and the public pages' settings (part 10a, paid extra `media`). */
final class MediaController
{
    use Concerns;

    /** What the screens need: places the person runs media for, series, providers, the settings. */
    public function options(Request $request, Media $media, Authorizer $authz): JsonResponse
    {
        $me = $this->me($request);
        $reach = $authz->reach($me, 'media.manage');
        abort_if($reach === [], 403, 'You may not do that here.');
        $s = $media->settings($me->church_id);

        return response()->json([
            'places' => ChurchUnit::query()->whereIn('id', $reach)->where('is_active', true)
                ->orderByRaw("case level when 'head_office' then 0 when 'area' then 1 when 'district' then 2 else 3 end")->orderBy('name')->get(['id', 'name']),
            'series' => SermonSeries::query()->where('church_id', $me->church_id)->orderByDesc('is_active')->orderBy('name')->get(['id', 'name', 'description', 'is_active']),
            'providers' => Player::PROVIDERS, 'statuses' => LiveStream::STATUSES,
            'settings' => ['public_pages' => $s->public_pages, 'cloudflare_code' => $s->cloudflare_code, 'intro' => $s->intro],
            'can_wide' => $authz->allows($me, 'media.manage'), 'public_url' => url('/watch'),
        ]);
    }

    public function saveSettings(Request $request, Media $media): JsonResponse
    {
        $media->saveSettings($this->me($request), $request->validate(['public_pages' => 'boolean', 'cloudflare_code' => 'nullable|string|max:120',
            'intro' => 'nullable|string|max:500']));

        return response()->json(['ok' => true]);
    }

    public function storeSeries(Request $request, Media $media): JsonResponse
    {
        $s = $media->saveSeries($this->me($request), null, $this->seriesRules($request));

        return response()->json(['id' => $s->id], 201);
    }

    public function updateSeries(Request $request, Media $media, string $id): JsonResponse
    {
        $s = SermonSeries::query()->where('church_id', $this->me($request)->church_id)->findOrFail($id);
        $media->saveSeries($this->me($request), $s, $this->seriesRules($request) + $request->validate(['is_active' => 'boolean']));

        return response()->json(['ok' => true]);
    }

    public function sermons(Request $request, Media $media): JsonResponse
    {
        $me = $this->me($request);
        $f = $request->validate(['q' => 'nullable|string|max:100', 'series_id' => 'nullable|uuid', 'state' => 'nullable|in:published,draft,all', 'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:10|max:100', 'all' => 'nullable|boolean']);
        $query = $media->sermons($me)
            ->when($f['series_id'] ?? null, fn ($q, $v) => $q->where('series_id', $v))
            ->when(($f['state'] ?? 'all') !== 'all', fn ($q) => $q->where('is_published', ($f['state'] ?? '') === 'published'))
            ->when($f['q'] ?? null, function ($q, $v) {
                $like = '%'.addcslashes($v, '%_\\').'%';
                $q->where(fn ($w) => $w->where('title', 'ilike', $like)->orWhere('speaker', 'ilike', $like)->orWhere('scripture', 'ilike', $like));
            });
        $total = (clone $query)->count();
        $per = ($f['all'] ?? false) ? 5000 : ($f['per_page'] ?? 50);
        $page = ($f['all'] ?? false) ? 1 : ($f['page'] ?? 1);
        $rows = $query->with('unit:id,name', 'series:id,name')->orderByDesc('preached_on')->orderByDesc('created_at')->offset(($page - 1) * $per)->limit($per)->get();

        return response()->json(['rows' => $rows->map(fn (Sermon $s) => self::sermonRow($s)), 'total' => $total, 'page' => $page, 'per_page' => $per,
            'can_add' => $rows->isNotEmpty() || app(Authorizer::class)->reach($me, 'media.manage') !== []]);
    }

    public function sermon(Request $request, Media $media, string $id): JsonResponse
    {
        $s = $media->sermons($this->me($request))->with('unit:id,name', 'series:id,name')->findOrFail($id);
        $code = $media->settings($s->church_id)->cloudflare_code;

        return response()->json(self::sermonRow($s) + ['summary' => $s->summary, 'notes' => $s->notes, 'speaker_member_id' => $s->speaker_member_id,
            'video' => Player::link($s->video_provider, $s->video_ref, $code), 'embed' => Player::embed($s->video_provider, $s->video_ref, $code),
            'public_url' => $s->is_published ? url('/sermons/'.$s->id) : null]);
    }

    public function storeSermon(Request $request, Media $media): JsonResponse
    {
        $d = $this->sermonRules($request);
        $s = $media->saveSermon($this->me($request), null, $this->unit($request, $d['unit_id']), $d);

        return response()->json(['id' => $s->id], 201);
    }

    public function updateSermon(Request $request, Media $media, string $id): JsonResponse
    {
        $d = $this->sermonRules($request);
        $s = $media->sermons($this->me($request))->findOrFail($id);
        $media->saveSermon($this->me($request), $s, $this->unit($request, $d['unit_id']), $d);

        return response()->json(['ok' => true]);
    }

    public function streams(Request $request, Media $media): JsonResponse
    {
        $me = $this->me($request);
        $f = $request->validate(['status' => 'nullable|in:coming,past,all']);
        $rows = $media->streams($me)
            ->when(($f['status'] ?? 'coming') === 'coming', fn ($q) => $q->whereIn('status', ['scheduled', 'live']))
            ->when(($f['status'] ?? 'coming') === 'past', fn ($q) => $q->whereIn('status', ['ended', 'cancelled']))
            ->with('unit:id,name')->orderBy(($f['status'] ?? 'coming') === 'coming' ? 'starts_at' : 'id', ($f['status'] ?? 'coming') === 'coming' ? 'asc' : 'desc')
            ->limit(500)->get();
        $code = $media->settings($me->church_id)->cloudflare_code;

        return response()->json(['rows' => $rows->map(fn (LiveStream $l) => self::streamRow($l, $code))]);
    }

    public function storeStream(Request $request, Media $media): JsonResponse
    {
        $d = $this->streamRules($request);
        $l = $media->schedule($this->me($request), null, $this->unit($request, $d['unit_id']), $d);

        return response()->json(['id' => $l->id], 201);
    }

    public function updateStream(Request $request, Media $media, string $id): JsonResponse
    {
        $d = $this->streamRules($request);
        $media->schedule($this->me($request), $this->stream($request, $media, $id), $this->unit($request, $d['unit_id']), $d);

        return response()->json(['ok' => true]);
    }

    public function status(Request $request, Media $media, string $id, string $to): JsonResponse
    {
        $media->setStatus($this->me($request), $this->stream($request, $media, $id), $to);

        return response()->json(['ok' => true]);
    }

    public function keep(Request $request, Media $media, string $id): JsonResponse
    {
        $d = $request->validate(['title' => 'nullable|string|max:200', 'speaker' => 'nullable|string|max:120', 'speaker_member_id' => 'nullable|uuid',
            'scripture' => 'nullable|string|max:200', 'series_id' => 'nullable|uuid', 'video' => 'nullable|string|max:500', 'is_published' => 'boolean']);
        $s = $media->keepAsSermon($this->me($request), $this->stream($request, $media, $id), array_filter($d, fn ($v) => $v !== null));

        return response()->json(['id' => $s->id], 201);
    }

    private function stream(Request $request, Media $media, string $id): LiveStream
    {
        return $media->streams($this->me($request))->with('unit')->findOrFail($id);
    }

    private function seriesRules(Request $request): array
    {
        return $request->validate(['name' => 'required|string|max:150', 'description' => 'nullable|string|max:1000']);
    }

    private function sermonRules(Request $request): array
    {
        return $request->validate(['unit_id' => 'required|uuid', 'title' => 'required|string|max:200', 'preached_on' => 'nullable|date', 'speaker' => 'nullable|string|max:120',
            'speaker_member_id' => 'nullable|uuid', 'scripture' => 'nullable|string|max:200', 'summary' => 'nullable|string|max:1000', 'notes' => 'nullable|string|max:20000',
            'series_id' => 'nullable|uuid', 'video_provider' => 'nullable|string|max:12', 'video' => 'nullable|string|max:500', 'is_published' => 'boolean']);
    }

    private function streamRules(Request $request): array
    {
        return $request->validate(['unit_id' => 'required|uuid', 'title' => 'required|string|max:200', 'starts_at' => 'required|date', 'provider' => 'required|string|max:12',
            'source' => 'required|string|max:500']);
    }

    private static function sermonRow(Sermon $s): array
    {
        return ['id' => $s->id, 'title' => $s->title, 'preached_on' => $s->preached_on->toDateString(), 'speaker' => $s->speaker, 'scripture' => $s->scripture,
            'unit' => ['id' => $s->unit_id, 'name' => $s->unit?->name], 'series' => $s->series ? ['id' => $s->series_id, 'name' => $s->series->name] : null,
            'video_provider' => $s->video_provider, 'has_video' => $s->video_ref !== null, 'is_published' => $s->is_published];
    }

    private static function streamRow(LiveStream $l, ?string $code): array
    {
        return ['id' => $l->id, 'title' => $l->title, 'starts_at' => $l->starts_at->toIso8601String(), 'status' => $l->status, 'provider' => $l->provider,
            'unit' => ['id' => $l->unit_id, 'name' => $l->unit?->name], 'went_live_at' => $l->went_live_at?->toIso8601String(), 'ended_at' => $l->ended_at?->toIso8601String(),
            'sermon_id' => $l->sermon_id, 'link' => Player::link($l->provider, $l->source_ref, $code), 'playable' => Player::embed($l->provider, $l->source_ref, $code) !== null];
    }
}
