<?php

namespace App\Http\Controllers\Api;

use App\Domain\Media\Media;
use App\Domain\Media\MediaException;
use App\Domain\Media\MediaFiles;
use App\Domain\Media\Player;
use App\Models\ChurchUnit;
use App\Models\LiveStream;
use App\Models\MediaSetting;
use App\Models\Sermon;
use App\Models\SermonSeries;
use App\Security\Authorizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/** Sermons, series, live services and the public pages' settings (part 10a, paid extra `media`). */
final class MediaController
{
    use Concerns;

    /** What the screens need: places the person runs media for, series, providers, the settings. */
    public function options(Request $request, Media $media, MediaFiles $files, Authorizer $authz): JsonResponse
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
            'settings' => ['public_pages' => $s->public_pages, 'cloudflare_code' => $s->cloudflare_code, 'intro' => $s->intro,
                'listen_url' => $s->listen_url, 'listen_type' => $s->listen_type],
            'listen_page' => url('/listen'),
            'can_wide' => $authz->allows($me, 'media.manage'), 'public_url' => url('/watch'),
            'stream' => self::streamSettings($s, $authz->allows($me, 'media.manage')),
            'storage' => $authz->allows($me, 'media.manage') ? self::storageSettings($s, $files) : null,
        ]);
    }

    /** The provider set-up, as the settings screen shows it: secret keys only say whether they are filled in. */
    private static function streamSettings(MediaSetting $s, bool $wide): array
    {
        $keys = (array) ($s->credentials ?? []);
        if ($s->stream_provider === 'own') {
            $keys += MediaSetting::OWN_DEFAULTS;
        }

        return ['provider' => $s->stream_provider, 'own_defaults' => MediaSetting::OWN_DEFAULTS, 'own_auth_url' => url('/media/own/auth'),
            'own_config' => $wide && $s->stream_provider === 'own' && filled($keys['token'] ?? null) ? self::ownConfig() : null, 'ready' => $s->streamReady(), 'youtube_privacy' => $s->youtube_privacy,
            'key_labels' => MediaSetting::KEYS, 'plain' => MediaSetting::PLAIN, 'channel' => $wide ? ($keys['channel'] ?? null) : null,
            'youtube_connected' => filled($keys['refresh_token'] ?? null), 'youtube_redirect' => url('/api/media/youtube/callback'),
            'keys' => $wide ? collect(MediaSetting::KEYS[$s->stream_provider] ?? [])->mapWithKeys(fn ($label, $k) => [$k => [
                'set' => filled($keys[$k] ?? null), 'value' => in_array($k, MediaSetting::PLAIN, true) ? ($keys[$k] ?? null) : null]])->all() : []];
    }

    /**
     * The lines the church's mediamtx.yml needs, to paste in. The token is not in them: the media server sends the
     * viewer's or Zoe's details to Zoe, and Zoe decides.
     */
    private static function ownConfig(): string
    {
        return implode("\n", [
            '# ZionEX Zoe: the media server asks Zoe who may stream and watch.',
            'authMethod: http',
            'authHTTPAddress: '.url('/media/own/auth'),
            'authHTTPExclude: []',
            '# Zoe checks streams and fetches recordings here (keep them on this machine).',
            'api: yes',
            'apiAddress: 127.0.0.1:9997',
            'playback: yes',
            'playbackAddress: 127.0.0.1:9996',
            '# Streams come in by RTMP and play by HLS; the other servers stay off (fewer open ports).',
            'rtmp: yes',
            'hls: yes',
            'rtsp: no',
            'webrtc: no',
            'srt: no',
            'moq: no',
            'pathDefaults:',
            '  record: yes',
            '  recordFormat: fmp4',
            '  # Zoe fetches each kept recording; the media server can then forget it.',
            '  recordDeleteAfter: 30d',
        ]);
    }

    public function saveStreamSettings(Request $request, Media $media): JsonResponse
    {
        $media->saveStreamSettings($this->me($request), $request->validate(['stream_provider' => 'nullable|string|max:12', 'keys' => 'nullable|array',
            'keys.*' => 'nullable|string|max:500', 'youtube_privacy' => 'nullable|in:public,unlisted']));

        return response()->json(['ok' => true]);
    }

    public function checkStream(Request $request, Media $media): JsonResponse
    {
        return response()->json(['message' => $media->checkProvider($this->me($request))]);
    }

    /** Start connecting the church's YouTube channel: the address to send the person to. */
    public function youtubeConnect(Request $request, Media $media): JsonResponse
    {
        $state = Str::random(40);
        $request->session()->put('youtube_state', $state);

        return response()->json(['url' => $media->youtubeConnectUrl($this->me($request), url('/api/media/youtube/callback'), $state)]);
    }

    /** Google sends the person back here; the state must be the one this person's session started with. */
    public function youtubeCallback(Request $request, Media $media): RedirectResponse
    {
        $state = (string) $request->session()->pull('youtube_state', '');
        $back = fn (string $k, string $v) => redirect('/app/live?'.http_build_query([$k => $v]));
        if ($state === '' || ! hash_equals($state, (string) $request->query('state', ''))) {
            return $back('youtube_error', 'That answer from Google does not match: press Connect again.');
        }
        if ($request->filled('error') || ! $request->filled('code')) {
            return $back('youtube_error', 'Google did not give access: '.mb_substr((string) $request->query('error', 'nothing came back'), 0, 80).'.');
        }
        try {
            $media->youtubeConnected($this->me($request), (string) $request->query('code'), url('/api/media/youtube/callback'));
            $said = $media->checkProvider($this->me($request));
        } catch (MediaException $e) {
            return $back('youtube_error', $e->getMessage());
        }

        return $back('youtube_ok', $said);
    }

    /** Where to send the video and the key, for the streaming software. Only for those who run this live service. */
    public function key(Request $request, Media $media, string $id): JsonResponse
    {
        $l = $this->stream($request, $media, $id);
        abort_unless($l->made_by_zoe && $media->mayManage($this->me($request), $l->unit), 404);

        return response()->json(['ingest_url' => $l->ingest_url, 'stream_key' => $l->stream_key]);
    }

    public function saveSettings(Request $request, Media $media): JsonResponse
    {
        $media->saveSettings($this->me($request), $request->validate(['public_pages' => 'boolean', 'cloudflare_code' => 'nullable|string|max:120',
            'intro' => 'nullable|string|max:500', 'listen_url' => 'nullable|string|max:500', 'listen_type' => 'nullable|in:audio/mpeg,audio/aac']));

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
        $own = $s->video_provider === 'own';
        $file = $own && $s->recording_path ? url('/api/sermons/'.$s->id.'/video.mp4') : null;

        return response()->json(self::sermonRow($s) + ['summary' => $s->summary, 'notes' => $s->notes, 'speaker_member_id' => $s->speaker_member_id,
            'video' => $own ? $file : Player::link($s->video_provider, $s->video_ref, $code), 'embed' => $own ? null : Player::embed($s->video_provider, $s->video_ref, $code),
            'file_url' => $file, 'recording_note' => $own ? $s->recording_note : null, 'public_url' => $s->is_published ? url('/sermons/'.$s->id) : null]);
    }

    /** A recording fetched from the church's own media server, for staff (published or not), with byte ranges. */
    public function sermonVideo(Request $request, Media $media, MediaFiles $files, string $id): Response
    {
        $s = $media->sermons($this->me($request))->findOrFail($id);
        abort_unless((bool) $s->recording_path, 404);

        return $files->serve($s->church_id, $s->recording_in_cloud, 'media', $s->recording_path, 'video/mp4', 'private, max-age=3600');
    }

    /** Where podcast audio and recordings go, the cloud storage's details (secrets only say whether they are filled in). */
    private static function storageSettings(MediaSetting $s, MediaFiles $files): array
    {
        $keys = (array) ($s->cloud_credentials ?? []);

        return ['file_storage' => $s->file_storage, 'ready' => $s->cloudReady(), 'note' => $s->storage_note, 'labels' => MediaSetting::CLOUD_KEYS,
            'plain' => MediaSetting::CLOUD_PLAIN, 'files' => $files->summary($s->church_id),
            'keys' => collect(MediaSetting::CLOUD_KEYS)->mapWithKeys(fn ($label, $k) => [$k => [
                'set' => filled($keys[$k] ?? null), 'value' => in_array($k, MediaSetting::CLOUD_PLAIN, true) ? ($keys[$k] ?? null) : null]])->all()];
    }

    public function saveFileStorage(Request $request, MediaFiles $files): JsonResponse
    {
        $files->saveStorage($this->me($request), $request->validate(['file_storage' => 'required|in:server,cloud', 'keys' => 'nullable|array',
            'keys.*' => 'nullable|string|max:500']));

        return response()->json(['ok' => true]);
    }

    public function checkFileStorage(Request $request, MediaFiles $files): JsonResponse
    {
        return response()->json(['message' => $files->checkStorage($this->me($request))]);
    }

    public function moveFiles(Request $request, MediaFiles $files): JsonResponse
    {
        $files->moveFiles($this->me($request));

        return response()->json(['ok' => true]);
    }

    public function fetchAgain(Request $request, Media $media, string $id): JsonResponse
    {
        $media->fetchAgain($this->me($request), $media->sermons($this->me($request))->with('unit')->findOrFail($id));

        return response()->json(['ok' => true]);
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
        $s = $media->settings($me->church_id);

        return response()->json(['rows' => $rows->map(fn (LiveStream $l) => self::streamRow($l, $s->cloudflare_code, $s->ownPlayer())),
            'can_make' => $media->provider($me->church_id) !== null, 'can_cast' => $s->listen_url !== null]);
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
        return $request->validate(['unit_id' => 'required|uuid', 'title' => 'required|string|max:200', 'starts_at' => 'required|date', 'provider' => 'nullable|string|max:12',
            'source' => 'nullable|string|max:500', 'make' => 'boolean', 'live_cast' => 'boolean']);
    }

    private static function sermonRow(Sermon $s): array
    {
        return ['id' => $s->id, 'title' => $s->title, 'preached_on' => $s->preached_on->toDateString(), 'speaker' => $s->speaker, 'scripture' => $s->scripture,
            'unit' => ['id' => $s->unit_id, 'name' => $s->unit?->name], 'series' => $s->series ? ['id' => $s->series_id, 'name' => $s->series->name] : null,
            'video_provider' => $s->video_provider, 'has_video' => $s->video_ref !== null, 'is_published' => $s->is_published];
    }

    private static function streamRow(LiveStream $l, ?string $code, ?string $own): array
    {
        return ['id' => $l->id, 'title' => $l->title, 'starts_at' => $l->starts_at->toIso8601String(), 'status' => $l->status, 'provider' => $l->provider,
            'unit' => ['id' => $l->unit_id, 'name' => $l->unit?->name], 'went_live_at' => $l->went_live_at?->toIso8601String(), 'ended_at' => $l->ended_at?->toIso8601String(),
            'sermon_id' => $l->sermon_id, 'link' => Player::link($l->provider, $l->source_ref, $code, $own), 'playable' => Player::embed($l->provider, $l->source_ref, $code, $own) !== null,
            'made_by_zoe' => $l->made_by_zoe, 'live_cast' => $l->live_cast, 'ingest_url' => $l->ingest_url, 'provider_note' => $l->provider_note];
    }
}
