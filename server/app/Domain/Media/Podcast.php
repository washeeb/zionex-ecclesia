<?php

namespace App\Domain\Media;

use App\Models\PodcastEpisode;
use App\Models\PodcastSetting;
use App\Models\Sermon;
use App\Models\User;
use App\Security\Authorizer;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ZionEX\Platform\Audit\Recorder;

/**
 * The church's podcast (part 10c, paid extra `media`). One show for the church, run by those with church-wide media
 * rights. Kept by Zoe: audio files on the church's server, served with the RSS feed that Apple Podcasts and Spotify
 * read. Or through a podcast host: Zoe only keeps the links.
 */
final class Podcast
{
    public const AUDIO = ['audio/mpeg' => 'mp3', 'audio/mp3' => 'mp3', 'audio/mp4' => 'm4a', 'audio/x-m4a' => 'm4a', 'audio/m4a' => 'm4a', 'video/mp4' => 'm4a'];

    public function __construct(private readonly Recorder $recorder, private readonly Authorizer $authz, private readonly MediaFiles $files) {}

    public function settings(string $churchId): PodcastSetting
    {
        return PodcastSetting::query()->find($churchId) ?? new PodcastSetting(['church_id' => $churchId]);
    }

    /** The largest upload this server takes, in bytes: Zoe's own limit or PHP's, whichever is smaller. */
    public static function uploadLimit(): int
    {
        return (int) min(array_filter([self::wantedLimit(), self::serverLimit()], fn ($n) => $n > 0));
    }

    /** Zoe's own limit (PODCAST_MAX_MB). */
    public static function wantedLimit(): int
    {
        return (int) config('zoe.podcast_max_mb') * 1024 * 1024;
    }

    /** What PHP on this server takes (0 when it sets no limit). */
    public static function serverLimit(): int
    {
        $bytes = function (string $v): int {
            $v = trim($v);
            $n = (int) $v;

            return match (strtolower(substr($v, -1))) {
                'g' => $n * 1024 ** 3, 'm' => $n * 1024 ** 2, 'k' => $n * 1024, default => $n
            };
        };
        $limits = array_filter([$bytes((string) ini_get('upload_max_filesize')), $bytes((string) ini_get('post_max_size'))], fn ($n) => $n > 0);

        return $limits ? (int) min($limits) : 0;
    }

    public function mayRun(User $me): bool
    {
        return $this->authz->allows($me, 'media.manage');
    }

    /** @param array<string, mixed> $d */
    public function saveSettings(User $by, array $d): PodcastSetting
    {
        $this->must($by);
        $s = $this->settings($by->church_id);
        $mode = (string) ($d['mode'] ?? $s->mode);
        if (! in_array($mode, ['zoe', 'host'], true)) {
            throw new MediaException('Choose kept by Zoe or a podcast host.');
        }
        $category = (string) ($d['category'] ?? $s->category);
        $sub = filled($d['subcategory'] ?? null) ? (string) $d['subcategory'] : null;
        if (! isset(PodcastSetting::CATEGORIES[$category]) || ($sub !== null && ! in_array($sub, PodcastSetting::CATEGORIES[$category], true))) {
            throw new MediaException('Choose a category from the list.');
        }
        $url = function (string $k) use ($d): ?string {
            $v = trim((string) ($d[$k] ?? ''));
            if ($v !== '' && ! preg_match('~^https://[^\s<>"]+$~', $v)) {
                throw new MediaException('Links start with https://.');
            }

            return $v !== '' ? mb_substr($v, 0, 500) : null;
        };
        $text = fn (string $k, int $max) => mb_substr(trim((string) ($d[$k] ?? '')), 0, $max) ?: null;
        $email = $text('owner_email', 150);
        if ($email !== null && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new MediaException('Check the owner\'s e-mail address.');
        }
        $s->fill(['mode' => $mode, 'title' => $text('title', 150), 'author' => $text('author', 150), 'description' => $text('description', 4000),
            'language' => preg_match('~^[a-z]{2}(-[A-Za-z]{2})?$~', (string) ($d['language'] ?? 'en')) ? (string) ($d['language'] ?? 'en') : 'en',
            'category' => $category, 'subcategory' => $sub, 'explicit' => (bool) ($d['explicit'] ?? false), 'owner_name' => $text('owner_name', 150),
            'owner_email' => $email, 'host_feed_url' => $url('host_feed_url'), 'apple_url' => $url('apple_url'), 'spotify_url' => $url('spotify_url'),
            'other_url' => $url('other_url'), 'is_open' => (bool) ($d['is_open'] ?? false)]);
        // Apple and Spotify turn a feed away without these.
        if ($s->is_open && $s->mode === 'zoe') {
            $missing = array_keys(array_filter(['the show\'s name' => $s->title, 'who it is by' => $s->author, 'what it is about' => $s->description,
                'the owner\'s e-mail' => $s->owner_email, 'the artwork' => $s->artwork_path], fn ($v) => blank($v)));
            if ($missing !== []) {
                throw new MediaException('Before opening the feed, add '.implode(', ', $missing).'.');
            }
        }
        if ($s->is_open && $s->mode === 'host' && ! $s->apple_url && ! $s->spotify_url && ! $s->other_url) {
            throw new MediaException('Add at least one link to the podcast at the host, Apple or Spotify before opening it.');
        }

        return $this->recorder->transaction(fn () => $this->recorder->save($by->actor(), $s, 'podcast.settings_changed'));
    }

    /** Square artwork, as Apple asks: JPEG or PNG, 1400 to 3000 pixels a side. */
    public function setArtwork(User $by, UploadedFile $file): PodcastSetting
    {
        $this->must($by);
        $ext = ['image/png' => 'png', 'image/jpeg' => 'jpg'][$file->getMimeType()] ?? null;
        $size = $ext ? @getimagesize($file->getRealPath()) : false;
        if ($ext === null || $size === false || $file->getSize() > 5 * 1024 * 1024) {
            throw new MediaException('Choose a JPEG or PNG picture of up to 5 MB.');
        }
        [$w, $h] = $size;
        if ($w !== $h || $w < 1400 || $w > 3000) {
            throw new MediaException("Apple Podcasts needs a square picture of 1400 to 3000 pixels a side; this one is {$w} × {$h}.");
        }
        $s = $this->settings($by->church_id);
        $old = $s->artwork_path;
        $s->artwork_path = $file->storeAs('artwork', 'artwork-'.Str::uuid7().'.'.$ext, 'podcast');

        return $this->recorder->transaction(function () use ($by, $s, $old) {
            $this->recorder->save($by->actor(), $s, 'podcast.artwork_changed');
            if ($old) {
                Storage::disk('podcast')->delete($old);
            }

            return $s;
        });
    }

    /** @param array<string, mixed> $d title, description, sermon_id, duration_seconds, season, episode, is_published */
    public function addEpisode(User $by, UploadedFile $audio, array $d): PodcastEpisode
    {
        $this->must($by);
        $mime = (string) $audio->getMimeType();
        $ext = self::AUDIO[$mime] ?? null;
        $given = strtolower($audio->getClientOriginalExtension());
        if ($ext === null || ($ext === 'm4a' && ! in_array($given, ['m4a', 'mp4', 'aac'], true))) {
            throw new MediaException('Choose an MP3 or M4A audio file.');
        }
        if ($audio->getSize() > self::uploadLimit()) {
            throw new MediaException('The file is larger than this server takes ('.intdiv(self::uploadLimit(), 1024 * 1024).' MB).');
        }
        $e = new PodcastEpisode(['church_id' => $by->church_id, 'created_by' => $by->id, 'audio_mime' => $ext === 'mp3' ? 'audio/mpeg' : 'audio/mp4',
            'audio_bytes' => $audio->getSize()]);
        $this->fill($by, $e, $d);
        [$e->audio_path, $e->audio_in_cloud] = $this->files->store($by->church_id, $audio, 'episodes', 'episode-'.Str::uuid7().'.'.$ext, 'podcast');
        try {
            return $this->recorder->transaction(fn () => $this->recorder->save($by->actor(), $e, 'podcast_episode.added'));
        } catch (\Throwable $t) {
            $this->files->remove($by->church_id, $e->audio_in_cloud, 'podcast', $e->audio_path);
            throw $t;
        }
    }

    public function updateEpisode(User $by, PodcastEpisode $e, array $d): PodcastEpisode
    {
        $this->must($by);
        $this->fill($by, $e, $d);

        return $this->recorder->transaction(fn () => $this->recorder->save($by->actor(), $e, 'podcast_episode.changed'));
    }

    /** Take an episode down for good: its audio file goes too. The audit trail keeps that it was there, and why. */
    public function removeEpisode(User $by, PodcastEpisode $e, string $reason): void
    {
        $this->must($by);
        $reason = trim($reason);
        if ($reason === '') {
            throw new MediaException('Give a reason. It is kept in the audit trail.');
        }
        [$path, $inCloud] = [$e->audio_path, $e->audio_in_cloud];
        $this->recorder->transaction(function () use ($by, $e, $reason) {
            $this->recorder->audit->recordRef($by->actor(), 'podcast_episode.removed', 'podcast_episode', $e->id,
                ['title' => [$e->title, null], 'published_at' => [$e->published_at?->toIso8601String(), null]], mb_substr($reason, 0, 255));
            $e->delete();
        });
        $this->files->remove($by->church_id, $inCloud, 'podcast', $path);
    }

    private function fill(User $by, PodcastEpisode $e, array $d): void
    {
        $sermon = null;
        if (filled($d['sermon_id'] ?? null)) {
            $sermon = Sermon::query()->where('church_id', $by->church_id)->find($d['sermon_id']) ?? throw new MediaException('There is no such sermon.');
        }
        $title = trim((string) ($d['title'] ?? '')) ?: ($sermon?->title ?? '');
        if ($title === '') {
            throw new MediaException('Give the episode a title.');
        }
        $description = trim((string) ($d['description'] ?? ''));
        if ($description === '' && $sermon) {
            $description = trim(implode("\n\n", array_filter([$sermon->speaker.($sermon->scripture ? ' · '.$sermon->scripture : ''), $sermon->summary])));
        }
        $whole = function (string $k, int $max) use ($d): ?int {
            $v = $d[$k] ?? null;
            if ($v === null || $v === '') {
                return null;
            }
            if (! is_numeric($v) || (int) $v < 1 || (int) $v > $max) {
                throw new MediaException('Check the season, episode number and length.');
            }

            return (int) $v;
        };
        $e->fill(['sermon_id' => $sermon?->id, 'title' => mb_substr($title, 0, 200), 'description' => mb_substr($description, 0, 10000) ?: null,
            'duration_seconds' => array_key_exists('duration_seconds', $d) ? $whole('duration_seconds', 86400) : $e->duration_seconds,
            'season' => $whole('season', 999), 'episode' => $whole('episode', 9999), 'is_published' => (bool) ($d['is_published'] ?? false)]);
        if ($e->is_published && ! $e->published_at) {
            $e->published_at = now();
        }
    }

    private function must(User $by): void
    {
        if (! Media::on() || ! $this->mayRun($by)) {
            throw new MediaException('Only someone who runs media for the whole church may change the podcast.');
        }
    }
}
