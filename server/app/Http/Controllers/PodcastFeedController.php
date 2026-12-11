<?php

namespace App\Http\Controllers;

use App\Domain\Media\Media;
use App\Domain\Media\MediaFiles;
use App\Domain\Media\Podcast;
use App\Models\Church;
use App\Models\LiveStream;
use App\Models\PodcastEpisode;
use App\Models\PodcastSetting;
use DOMDocument;
use DOMElement;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * The public side of the podcast (part 10c): the RSS feed Apple Podcasts and Spotify read, the audio files (with byte
 * ranges, which Apple requires), the artwork and a plain page with the episodes. Only while the church has opened the
 * podcast and the licence names the media extra; only published episodes.
 */
final class PodcastFeedController
{
    private const ITUNES = 'http://www.itunes.com/dtds/podcast-1.0.dtd';

    private const PODCAST = 'https://podcastindex.org/namespace/1.0';

    public function __construct(private readonly Podcast $podcast) {}

    public function feed(): Response
    {
        [$church, $s] = $this->open('zoe');
        $episodes = $this->published($church);
        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = true;
        $rss = $doc->appendChild($doc->createElement('rss'));
        $rss->setAttribute('version', '2.0');
        $rss->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:itunes', self::ITUNES);
        $rss->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:atom', 'http://www.w3.org/2005/Atom');
        $ch = $rss->appendChild($doc->createElement('channel'));
        $text = function (DOMElement $parent, string $name, ?string $value, ?string $ns = null) use ($doc): DOMElement {
            $el = $ns ? $doc->createElementNS($ns, $name) : $doc->createElement($name);
            $el->appendChild($doc->createTextNode((string) $value));

            return $parent->appendChild($el);
        };
        $self = $ch->appendChild($doc->createElementNS('http://www.w3.org/2005/Atom', 'atom:link'));
        $self->setAttribute('href', url('/podcast/feed.xml'));
        $self->setAttribute('rel', 'self');
        $self->setAttribute('type', 'application/rss+xml');
        $text($ch, 'title', $s->title);
        $text($ch, 'link', url('/podcast'));
        $text($ch, 'language', $s->language);
        $text($ch, 'description', $s->description);
        $text($ch, 'copyright', '© '.now()->year.' '.$church->name);
        $text($ch, 'itunes:author', $s->author, self::ITUNES);
        $text($ch, 'itunes:summary', $s->description, self::ITUNES);
        $text($ch, 'itunes:explicit', $s->explicit ? 'true' : 'false', self::ITUNES);
        $text($ch, 'itunes:type', 'episodic', self::ITUNES);
        $image = $ch->appendChild($doc->createElementNS(self::ITUNES, 'itunes:image'));
        $image->setAttribute('href', url('/podcast/artwork').'?v='.$s->version);
        $owner = $ch->appendChild($doc->createElementNS(self::ITUNES, 'itunes:owner'));
        $text($owner, 'itunes:name', $s->owner_name ?: $s->author, self::ITUNES);
        $text($owner, 'itunes:email', $s->owner_email, self::ITUNES);
        $cat = $ch->appendChild($doc->createElementNS(self::ITUNES, 'itunes:category'));
        $cat->setAttribute('text', $s->category);
        if ($s->subcategory) {
            $sub = $cat->appendChild($doc->createElementNS(self::ITUNES, 'itunes:category'));
            $sub->setAttribute('text', $s->subcategory);
        }
        // The live cast (part 10d): live services marked for it, as Podcasting 2.0 live items. Apps that know them show
        // "live" and play the church's live audio; others ignore them.
        $media = app(Media::class)->settings($church->id);
        if ($media->listen_url) {
            $rss->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:podcast', self::PODCAST);
            $casts = LiveStream::query()->where('church_id', $church->id)->where('live_cast', true)
                ->where(fn ($q) => $q->where('status', 'live')
                    ->orWhere(fn ($w) => $w->where('status', 'scheduled')->whereBetween('starts_at', [now()->subHours(3), now()->addDays(14)]))
                    ->orWhere(fn ($w) => $w->where('status', 'ended')->where('ended_at', '>=', now()->subDay())))
                ->orderBy('starts_at')->limit(20)->get();
            foreach ($casts as $l) {
                $start = $l->went_live_at ?? $l->starts_at;
                $live = $ch->appendChild($doc->createElementNS(self::PODCAST, 'podcast:liveItem'));
                $live->setAttribute('status', ['scheduled' => 'pending', 'live' => 'live', 'ended' => 'ended'][$l->status]);
                $live->setAttribute('start', $start->toIso8601String());
                $live->setAttribute('end', ($l->ended_at ?? $start->addHours(2))->toIso8601String());
                $text($live, 'title', $l->title);
                $text($live, 'description', $l->title.' · live from '.$church->name);
                $guid = $text($live, 'guid', 'zoe-live-'.$l->id);
                $guid->setAttribute('isPermaLink', 'false');
                $enc = $live->appendChild($doc->createElement('enclosure'));
                $enc->setAttribute('url', $media->listen_url);
                $enc->setAttribute('type', $media->listen_type);
                $enc->setAttribute('length', '0');
                $link = $live->appendChild($doc->createElementNS(self::PODCAST, 'podcast:contentLink'));
                $link->setAttribute('href', url('/listen'));
                $link->appendChild($doc->createTextNode('Listen live'));
            }
        }
        foreach ($episodes as $e) {
            $item = $ch->appendChild($doc->createElement('item'));
            $text($item, 'title', $e->title);
            $text($item, 'description', $e->description ?? $e->title);
            $text($item, 'itunes:summary', $e->description ?? $e->title, self::ITUNES);
            $guid = $text($item, 'guid', 'zoe-episode-'.$e->id);
            $guid->setAttribute('isPermaLink', 'false');
            $text($item, 'pubDate', $e->published_at->toRfc2822String());
            $enc = $item->appendChild($doc->createElement('enclosure'));
            $enc->setAttribute('url', url('/podcast/audio/'.$e->id.'.'.$e->extension()));
            $enc->setAttribute('length', (string) $e->audio_bytes);
            $enc->setAttribute('type', $e->audio_mime);
            if ($e->duration_seconds) {
                $text($item, 'itunes:duration', (string) $e->duration_seconds, self::ITUNES);
            }
            if ($e->season) {
                $text($item, 'itunes:season', (string) $e->season, self::ITUNES);
            }
            if ($e->episode) {
                $text($item, 'itunes:episode', (string) $e->episode, self::ITUNES);
            }
            $text($item, 'itunes:explicit', $s->explicit ? 'true' : 'false', self::ITUNES);
        }

        return response($doc->saveXML(), 200, ['Content-Type' => 'application/rss+xml; charset=UTF-8', 'Cache-Control' => 'public, max-age=300']);
    }

    /** The audio, straight from the church's server, answering byte ranges (Apple Podcasts asks for them). */
    public function audio(MediaFiles $files, string $episode, string $ext): SymfonyResponse
    {
        [$church] = $this->open('zoe');
        $e = PodcastEpisode::query()->where('church_id', $church->id)->where('is_published', true)->findOrFail($episode);
        abort_unless($ext === $e->extension() && $e->audio_path, 404);

        return $files->serve($church->id, $e->audio_in_cloud, 'podcast', $e->audio_path, $e->audio_mime, 'public, max-age=86400');
    }

    public function artwork(): BinaryFileResponse
    {
        [, $s] = $this->open('zoe');
        abort_unless($s->artwork_path && Storage::disk('podcast')->exists($s->artwork_path), 404);

        return response()->file(Storage::disk('podcast')->path($s->artwork_path), ['Cache-Control' => 'public, max-age=86400']);
    }

    /** A plain page: listen here, or in Apple Podcasts, Spotify or the church's host. */
    public function page(): Response
    {
        [$church, $s] = $this->open();
        $links = collect(['Apple Podcasts' => $s->apple_url, 'Spotify' => $s->spotify_url, 'Other apps' => $s->other_url])->filter()
            ->map(fn ($u, $label) => '<a href="'.e($u).'" rel="noopener">'.e($label).'</a>')->implode(' · ');
        $body = ($s->description ? '<p>'.nl2br(e($s->description)).'</p>' : '').($links ? '<p>Listen in '.$links.'</p>' : '');
        $media = app(Media::class)->settings($church->id);
        $cast = $media->listen_url ? LiveStream::query()->where('church_id', $church->id)->where('live_cast', true)->where('status', 'live')->orderByDesc('went_live_at')->first() : null;
        if ($cast) {
            $body .= '<p class="live"><strong>Live now: '.e($cast->title).'</strong> · <a href="'.e(url('/listen')).'">Listen live</a></p>';
        }
        if ($s->mode === 'zoe') {
            $body .= '<p class="small">Other podcast apps: add <a href="'.e(url('/podcast/feed.xml')).'">'.e(url('/podcast/feed.xml')).'</a></p>';
            $episodes = $this->published($church)->take(50);
            $body .= $episodes->isEmpty() ? '<p>No episodes yet.</p>' : '<ul class="list">'.$episodes->map(fn (PodcastEpisode $e) => '<li><strong>'.e($e->title).'</strong><br><span class="small">'
                .e($e->published_at->format('j M Y')).($e->duration_seconds ? ' · '.e(gmdate($e->duration_seconds >= 3600 ? 'G:i:s' : 'i:s', $e->duration_seconds)) : '').'</span>'
                .'<audio controls preload="none" src="'.e(url('/podcast/audio/'.$e->id.'.'.$e->extension())).'"></audio>'
                .($e->description ? '<p class="small">'.nl2br(e(mb_substr($e->description, 0, 500))).'</p>' : '').'</li>')->implode('').'</ul>';
        }
        $art = $s->mode === 'zoe' && $s->artwork_path ? '<img src="'.e(url('/podcast/artwork').'?v='.$s->version).'" alt="" class="art">' : '';
        $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            .'<title>'.e(($s->title ?: 'Podcast').' · '.$church->name).'</title>'
            .($s->mode === 'zoe' ? '<link rel="alternate" type="application/rss+xml" title="'.e($s->title).'" href="'.e(url('/podcast/feed.xml')).'">' : '').'<style>'
            .'body{font-family:system-ui,sans-serif;max-width:48rem;margin:2rem auto;padding:0 1rem;line-height:1.5;color:#222;background:#fff}'
            .'h1{font-size:1.4rem;margin:0}h2{font-size:1rem;font-weight:400;color:#666;margin:0 0 1rem}.small{color:#666;font-size:.9rem}a{color:#6b1a3a}'
            .'.art{width:160px;height:160px;border-radius:8px;float:right;margin:0 0 1rem 1rem}.list{list-style:none;padding:0;clear:both}'
            .'.list li{padding:.75rem 0;border-bottom:1px solid #ddd}.live{padding:.5rem .75rem;border:1px solid #c33;border-radius:6px}audio{display:block;width:100%;margin-top:.5rem}'
            .'@media(prefers-color-scheme:dark){body{background:#111;color:#eee}.small,h2{color:#aaa}a{color:#e0c060}.list li{border-color:#333}}'
            .'</style></head><body>'.$art.'<h1>'.e($s->title ?: $church->name).'</h1><h2>'.e($s->author ?: $church->name).'</h2>'.$body.'</body></html>';

        return response($html)->header('Cache-Control', 'no-cache');
    }

    /** @return array{0: Church, 1: PodcastSetting} */
    private function open(?string $mode = null): array
    {
        $church = Church::query()->orderBy('created_at')->first();
        $s = $church ? $this->podcast->settings($church->id) : null;
        abort_unless($church && Media::on() && $s->is_open && ($mode === null || $s->mode === $mode), 404);

        return [$church, $s];
    }

    private function published(Church $church)
    {
        return PodcastEpisode::query()->where('church_id', $church->id)->where('is_published', true)->orderByDesc('published_at')->limit(1000)->get();
    }
}
