<?php

namespace App\Http\Controllers;

use App\Domain\Media\Media;
use App\Domain\Media\Player;
use App\Models\Church;
use App\Models\LiveStream;
use App\Models\Sermon;
use App\Models\SermonSeries;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The church's public pages for the live stream and sermons (part 10a). Plain server pages, like the giving page, so
 * they open fast on any phone without the back office. The player is the stream provider's own, embedded from an
 * address built from the stored id; nothing typed by staff goes into the page unescaped.
 */
final class WatchController
{
    public function __construct(private readonly Media $media) {}

    public function watch(): Response
    {
        $church = $this->open();
        if ($church instanceof Response) {
            return $church;
        }
        $settings = $this->media->settings($church->id);
        $code = $settings->cloudflare_code;
        $live = LiveStream::query()->where('church_id', $church->id)->where('status', 'live')->with('unit:id,name')->orderByDesc('went_live_at')->get();
        $next = LiveStream::query()->where('church_id', $church->id)->where('status', 'scheduled')->where('starts_at', '>=', now()->subHours(3))
            ->with('unit:id,name')->orderBy('starts_at')->limit(5)->get();
        $body = '';
        foreach ($live as $l) {
            $body .= '<section><p class="badge">Live now</p><h3>'.e($l->title).'</h3><p class="small">'.e($l->unit?->name).'</p>'
                .$this->player(Player::embed($l->provider, $l->source_ref, $code, $settings->ownPlayer()), $l->title)
                .($l->live_cast && $settings->listen_url ? '<p><a href="'.e(url('/listen')).'">Listen only</a> <span class="small">(uses far less data)</span></p>' : '').'</section>';
        }
        if ($live->isEmpty()) {
            $body .= '<p>Nothing is live right now.</p>';
        }
        if ($next->isNotEmpty()) {
            $body .= '<h3>Coming up</h3><ul>'.$next->map(fn (LiveStream $l) => '<li><strong>'.e($l->title).'</strong> <span class="small">'
                .e($l->starts_at->timezone(config('app.timezone'))->format('D j M, g:i a')).' · '.e($l->unit?->name).'</span></li>')->implode('').'</ul>';
        }
        $body .= '<p><a href="'.e(url('/sermons')).'">Sermons</a>'.($settings->listen_url ? ' · <a href="'.e(url('/listen')).'">Listen live</a>' : '').'</p>';

        return $this->page($church, 'Watch', $body, $live->isNotEmpty() ? 0 : 60);
    }

    public function sermons(Request $request): Response
    {
        $church = $this->open();
        if ($church instanceof Response) {
            return $church;
        }
        $f = $request->validate(['series' => 'nullable|uuid', 'q' => 'nullable|string|max:100', 'page' => 'nullable|integer|min:1|max:1000']);
        $page = (int) ($f['page'] ?? 1);
        $query = Sermon::query()->where('church_id', $church->id)->where('is_published', true)
            ->when($f['series'] ?? null, fn ($q, $v) => $q->where('series_id', $v))
            ->when($f['q'] ?? null, function ($q, $v) {
                $like = '%'.addcslashes($v, '%_\\').'%';
                $q->where(fn ($w) => $w->where('title', 'ilike', $like)->orWhere('speaker', 'ilike', $like)->orWhere('scripture', 'ilike', $like));
            });
        $total = (clone $query)->count();
        $rows = $query->with('series:id,name')->orderByDesc('preached_on')->orderByDesc('created_at')->offset(($page - 1) * 20)->limit(20)->get();
        $series = SermonSeries::query()->where('church_id', $church->id)->where('is_active', true)
            ->whereHas('sermons', fn ($q) => $q->where('is_published', true))->orderBy('name')->get(['id', 'name']);
        $body = '<form method="get" action="'.e(url('/sermons')).'" class="find"><input name="q" placeholder="Title, preacher or scripture" value="'.e($f['q'] ?? '').'">'
            .($series->isEmpty() ? '' : '<select name="series"><option value="">Every series</option>'.$series->map(fn ($s) => '<option value="'.e($s->id).'"'
                .(($f['series'] ?? null) === $s->id ? ' selected' : '').'>'.e($s->name).'</option>')->implode('').'</select>')
            .'<button type="submit">Find</button></form>';
        $body .= $rows->isEmpty() ? '<p>No sermons yet.</p>' : '<ul class="list">'.$rows->map(fn (Sermon $s) => '<li><a href="'.e(url('/sermons/'.$s->id)).'"><strong>'
            .e($s->title).'</strong></a><br><span class="small">'.e($s->speaker).' · '.e($s->preached_on->format('j M Y'))
            .($s->scripture ? ' · '.e($s->scripture) : '').($s->series ? ' · '.e($s->series->name) : '').'</span></li>')->implode('').'</ul>';
        if ($total > $page * 20) {
            $body .= '<p><a href="'.e(url('/sermons').'?'.http_build_query(array_filter(['q' => $f['q'] ?? null, 'series' => $f['series'] ?? null, 'page' => $page + 1]))).'">Older sermons</a></p>';
        }
        $body .= '<p><a href="'.e(url('/watch')).'">Watch live</a></p>';

        return $this->page($church, 'Sermons', $body);
    }

    public function sermon(string $sermon): Response
    {
        $church = $this->open();
        if ($church instanceof Response) {
            return $church;
        }
        $s = Sermon::query()->where('church_id', $church->id)->where('is_published', true)->with('series:id,name', 'unit:id,name')->find($sermon);
        if (! $s) {
            return $this->page($church, 'Sermons', '<p>That sermon is not here.</p><p><a href="'.e(url('/sermons')).'">All sermons</a></p>', null, 404);
        }
        $code = $this->media->settings($church->id)->cloudflare_code;
        $body = '<h3>'.e($s->title).'</h3><p class="small">'.e($s->speaker).' · '.e($s->preached_on->format('j M Y')).' · '.e($s->unit?->name)
            .($s->series ? ' · <a href="'.e(url('/sermons').'?series='.$s->series_id).'">'.e($s->series->name).'</a>' : '').'</p>'
            .($s->scripture ? '<p><strong>'.e($s->scripture).'</strong></p>' : '')
            .($s->video_provider === 'own'
                ? ($s->recording_path ? '<div class="player"><video controls preload="metadata" playsinline src="'.e(url('/sermons/'.$s->id.'/video.mp4')).'"></video></div>'
                    : '<p class="small">The recording is on its way.</p>')
                : $this->player(Player::embed($s->video_provider, $s->video_ref, $code), $s->title))
            .($s->summary ? '<p>'.nl2br(e($s->summary)).'</p>' : '')
            .($s->notes ? '<h3>Notes</h3><div class="notes">'.nl2br(e($s->notes)).'</div>' : '')
            .'<p><a href="'.e(url('/sermons')).'">All sermons</a></p>';

        return $this->page($church, $s->title, $body);
    }

    /** A published sermon's recording from the church's own media server, with byte ranges (seeking needs them). */
    public function video(string $sermon): BinaryFileResponse
    {
        $church = $this->open();
        abort_if($church instanceof Response, 404);
        $s = Sermon::query()->where('church_id', $church->id)->where('is_published', true)->findOrFail($sermon);
        abort_unless($s->recording_path && Storage::disk('media')->exists($s->recording_path), 404);

        return response()->file(Storage::disk('media')->path($s->recording_path), ['Content-Type' => 'video/mp4', 'Accept-Ranges' => 'bytes', 'Cache-Control' => 'public, max-age=86400']);
    }

    /**
     * The live cast: the church's live audio in a plain player, light enough for any phone. What is live, or coming up,
     * among the live services marked as a live cast.
     */
    public function listen(): Response
    {
        $church = $this->open();
        if ($church instanceof Response) {
            return $church;
        }
        $s = $this->media->settings($church->id);
        if (! $s->listen_url) {
            return $this->page($church, 'Listen', '<p>There is no live audio here.</p><p><a href="'.e(url('/watch')).'">Watch</a></p>', null, 404);
        }
        $live = LiveStream::query()->where('church_id', $church->id)->where('live_cast', true)->where('status', 'live')->orderByDesc('went_live_at')->first();
        $next = LiveStream::query()->where('church_id', $church->id)->where('live_cast', true)->where('status', 'scheduled')
            ->where('starts_at', '>=', now()->subHours(3))->orderBy('starts_at')->limit(5)->get();
        $body = $live ? '<p class="badge">Live now</p><h3>'.e($live->title).'</h3>' : '<p>Nothing is live right now. When a service starts, press play.</p>';
        $body .= '<audio controls preload="none" src="'.e($s->listen_url).'" style="width:100%;margin:.75rem 0"><a href="'.e($s->listen_url).'">Open the live audio</a></audio>';
        if ($next->isNotEmpty()) {
            $body .= '<h3>Coming up</h3><ul>'.$next->map(fn (LiveStream $l) => '<li><strong>'.e($l->title).'</strong> <span class="small">'
                .e($l->starts_at->timezone(config('app.timezone'))->format('D j M, g:i a')).'</span></li>')->implode('').'</ul>';
        }
        $body .= '<p class="small">In a podcast app that plays live episodes, the podcast feed shows it too.</p><p><a href="'.e(url('/watch')).'">Watch</a> · <a href="'.e(url('/sermons')).'">Sermons</a></p>';

        return $this->page($church, 'Listen live', $body); // no refresh: it would stop the audio
    }

    /** The church, if its pages are open; otherwise the page saying so. */
    private function open(): Church|Response
    {
        $church = Church::query()->orderBy('created_at')->first();
        if (! $church || ! Media::on() || ! $this->media->settings($church->id)->public_pages) {
            return response('<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Not open</title>'
                .'<p style="font-family:system-ui;margin:3rem auto;max-width:30rem;padding:0 1rem">These pages are not open.</p>', 404);
        }

        return $church;
    }

    private function player(?string $embed, string $title): string
    {
        return $embed ? '<div class="player"><iframe src="'.e($embed).'" title="'.e($title).'" loading="lazy" allowfullscreen'
            .' allow="accelerometer; autoplay; encrypted-media; gyroscope; picture-in-picture; fullscreen" referrerpolicy="strict-origin-when-cross-origin"></iframe></div>' : '';
    }

    private function page(Church $church, string $title, string $body, ?int $refresh = null, int $status = 200): Response
    {
        $intro = $this->media->settings($church->id)->intro;
        $logo = $church->logo_path ? '<img src="'.e(url('/api/church/logo')).'" alt="" class="logo">' : '';
        $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            .($refresh ? '<meta http-equiv="refresh" content="'.$refresh.'">' : '').'<title>'.e($title.' · '.$church->name).'</title><style>'
            .'body{font-family:system-ui,sans-serif;max-width:48rem;margin:2rem auto;padding:0 1rem;line-height:1.5;color:#222;background:#fff}'
            .'header{display:flex;gap:.75rem;align-items:center;margin-bottom:1rem}.logo{height:48px;width:auto}h1{font-size:1.4rem;margin:0}h2{font-size:1rem;font-weight:400;color:#666;margin:0}'
            .'h3{font-size:1.15rem;margin:1.25rem 0 .25rem}.small{color:#666;font-size:.9rem}a{color:#6b1a3a}'
            .'.player{position:relative;aspect-ratio:16/9;background:#000;border-radius:8px;overflow:hidden;margin:.75rem 0}.player iframe,.player video{position:absolute;inset:0;width:100%;height:100%;border:0}'
            .'.badge{display:inline-block;margin:0;padding:.1rem .5rem;border-radius:4px;background:#c33;color:#fff;font-weight:600;font-size:.8rem}'
            .'.find{display:flex;gap:.5rem;flex-wrap:wrap;margin:0 0 1rem}.find input,.find select{flex:1 1 12rem;padding:.5rem;font:inherit;border:1px solid #999;border-radius:6px;background:inherit;color:inherit}'
            .'.find button{font:inherit;font-weight:600;padding:.5rem 1rem;border-radius:6px;border:0;background:#6b1a3a;color:#fff;cursor:pointer}'
            .'.list{list-style:none;padding:0}.list li{padding:.6rem 0;border-bottom:1px solid #ddd}.notes{white-space:normal}'
            .'@media(prefers-color-scheme:dark){body{background:#111;color:#eee}.small,h2{color:#aaa}a{color:#e0c060}.list li{border-color:#333}.find button{background:#c9a227;color:#111}}'
            .'</style></head><body><header>'.$logo.'<div><h1>'.e($church->name).'</h1><h2>'.e($title).'</h2></div></header>'
            .($intro ? '<p>'.e($intro).'</p>' : '').$body.'</body></html>';

        return response($html, $status)->header('Cache-Control', 'no-cache');
    }
}
