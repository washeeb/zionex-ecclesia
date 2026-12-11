<?php

namespace App\Domain\Media;

use App\Models\ChurchUnit;
use App\Models\LiveStream;
use App\Models\MediaSetting;
use App\Models\Member;
use App\Models\Sermon;
use App\Models\SermonSeries;
use App\Models\User;
use App\Security\Authorizer;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Throwable;
use ZionEX\Platform\Audit\Recorder;

/**
 * Sermons and the live stream (part 10a, paid extra `media`). media.manage at a place runs its sermons and live
 * services and those of the places under it; series and the public pages are church-wide. Published sermons and live
 * services show on the church's public pages (/watch, /sermons) once the church opens them.
 */
final class Media
{
    public function __construct(private readonly Recorder $recorder, private readonly Authorizer $authz) {}

    public static function on(): bool
    {
        return Authorizer::licensed('media.manage');
    }

    public function settings(string $churchId): MediaSetting
    {
        return MediaSetting::query()->find($churchId) ?? new MediaSetting(['church_id' => $churchId]);
    }

    /** @param array<string, mixed> $d public_pages, cloudflare_code, intro */
    public function saveSettings(User $by, array $d): MediaSetting
    {
        $this->mustWide($by);
        $code = trim((string) ($d['cloudflare_code'] ?? ''));
        if ($code !== '' && preg_match('~(customer-[a-z0-9]{6,40})~', $code, $m)) {
            $code = $m[1];
        } elseif ($code !== '') {
            throw new MediaException('The Cloudflare address starts with customer-, as in customer-abc123.cloudflarestream.com.');
        }
        $s = $this->settings($by->church_id);
        $s->fill(['public_pages' => (bool) ($d['public_pages'] ?? false), 'cloudflare_code' => $code ?: null,
            'intro' => mb_substr(trim((string) ($d['intro'] ?? '')), 0, 500) ?: null]);

        return $this->recorder->transaction(fn () => $this->recorder->save($by->actor(), $s, 'media.settings_changed'));
    }

    // ---- Series ---------------------------------------------------------------------------------------------------

    public function saveSeries(User $by, ?SermonSeries $s, array $d): SermonSeries
    {
        if (! $this->authz->holdsAnywhere($by, 'media.manage')) {
            throw new MediaException('You may not do that here.');
        }
        $name = trim((string) ($d['name'] ?? ''));
        if ($name === '') {
            throw new MediaException('Give the series a name.');
        }
        $s ??= new SermonSeries(['church_id' => $by->church_id]);
        if (SermonSeries::query()->where('church_id', $by->church_id)->whereRaw('lower(name) = ?', [mb_strtolower($name)])->when($s->exists, fn ($q) => $q->whereKeyNot($s->id))->exists()) {
            throw new MediaException("There is already a series called {$name}.");
        }
        $s->fill(['name' => mb_substr($name, 0, 150), 'description' => mb_substr(trim((string) ($d['description'] ?? '')), 0, 1000) ?: null,
            'is_active' => (bool) ($d['is_active'] ?? true)]);

        return $this->recorder->transaction(fn () => $this->recorder->save($by->actor(), $s, $s->exists ? 'sermon_series.changed' : 'sermon_series.added'));
    }

    // ---- Sermons --------------------------------------------------------------------------------------------------

    /** Sermons at the places the person runs media for. */
    public function sermons(User $me): Builder
    {
        return Sermon::query()->where('church_id', $me->church_id)->whereIn('unit_id', $this->authz->reach($me, 'media.manage'));
    }

    public function mayManage(User $me, ChurchUnit $at): bool
    {
        return $this->authz->allows($me, 'media.manage', $at);
    }

    /** @param array<string, mixed> $d title, preached_on, speaker, speaker_member_id, scripture, summary, notes, series_id, video_provider, video, is_published */
    public function saveSermon(User $by, ?Sermon $s, ChurchUnit $at, array $d): Sermon
    {
        if ($at->church_id !== $by->church_id || ! $this->mayManage($by, $at) || ($s && ! $this->mayManage($by, $s->unit))) {
            throw new MediaException('You may not do that here.');
        }
        $title = trim((string) ($d['title'] ?? ''));
        $speaker = trim((string) ($d['speaker'] ?? ''));
        $member = null;
        if (filled($d['speaker_member_id'] ?? null)) {
            $member = Member::query()->where('church_id', $by->church_id)->find($d['speaker_member_id']);
            if (! $member) {
                throw new MediaException('Choose the member who preached, or type the name.');
            }
            $speaker = $speaker ?: trim($member->first_name.' '.$member->last_name);
        }
        if ($title === '' || $speaker === '') {
            throw new MediaException($title === '' ? 'Give the sermon a title.' : 'Say who preached.');
        }
        $on = $this->day($d['preached_on'] ?? null) ?? today()->toDateString();
        if ($on > today()->toDateString()) {
            throw new MediaException('It cannot be preached on a day still to come.');
        }
        $series = null;
        if (filled($d['series_id'] ?? null)) {
            $series = SermonSeries::query()->where('church_id', $by->church_id)->find($d['series_id']);
            if (! $series) {
                throw new MediaException('There is no such series.');
            }
        }
        [$provider, $ref, $code] = $this->video($d['video_provider'] ?? null, $d['video'] ?? null);
        $publish = (bool) ($d['is_published'] ?? false);
        $s ??= new Sermon(['church_id' => $by->church_id, 'created_by' => $by->id]);
        $s->fill(['unit_id' => $at->id, 'series_id' => $series?->id, 'title' => mb_substr($title, 0, 200), 'preached_on' => $on, 'speaker' => mb_substr($speaker, 0, 120),
            'speaker_member_id' => $member?->id, 'scripture' => mb_substr(trim((string) ($d['scripture'] ?? '')), 0, 200) ?: null,
            'summary' => mb_substr(trim((string) ($d['summary'] ?? '')), 0, 1000) ?: null, 'notes' => trim((string) ($d['notes'] ?? '')) ?: null,
            'video_provider' => $provider, 'video_ref' => $ref, 'is_published' => $publish]);
        if ($publish && ! $s->published_at) {
            $s->published_at = now();
        }

        return $this->recorder->transaction(function () use ($by, $s, $code) {
            $this->rememberCloudflare($by, $code);

            return $this->recorder->save($by->actor(), $s, $s->exists ? 'sermon.changed' : 'sermon.added');
        });
    }

    // ---- Live services --------------------------------------------------------------------------------------------

    public function streams(User $me): Builder
    {
        return LiveStream::query()->where('church_id', $me->church_id)->whereIn('unit_id', $this->authz->reach($me, 'media.manage'));
    }

    /** @param array<string, mixed> $d title, starts_at, provider, source */
    public function schedule(User $by, ?LiveStream $l, ChurchUnit $at, array $d): LiveStream
    {
        if ($at->church_id !== $by->church_id || ! $this->mayManage($by, $at) || ($l && ! $this->mayManage($by, $l->unit))) {
            throw new MediaException('You may not do that here.');
        }
        if ($l && in_array($l->status, ['ended', 'cancelled'], true)) {
            throw new MediaException('It has ended; its record stays as it was.');
        }
        $title = trim((string) ($d['title'] ?? ''));
        if ($title === '') {
            throw new MediaException('Give the live service a title, such as Sunday service.');
        }
        try {
            $starts = CarbonImmutable::parse((string) ($d['starts_at'] ?? ''));
        } catch (Throwable) {
            throw new MediaException('Say when it starts.');
        }
        [$provider, $ref, $code] = $this->video($d['provider'] ?? null, $d['source'] ?? null);
        if (! $provider) {
            throw new MediaException('Say where it streams from: paste the YouTube, Cloudflare Stream or Mux link.');
        }
        $l ??= new LiveStream(['church_id' => $by->church_id, 'created_by' => $by->id]);
        $l->fill(['unit_id' => $at->id, 'title' => mb_substr($title, 0, 200), 'starts_at' => $starts, 'provider' => $provider, 'source_ref' => $ref]);

        return $this->recorder->transaction(function () use ($by, $l, $code) {
            $this->rememberCloudflare($by, $code);

            return $this->recorder->save($by->actor(), $l, $l->exists ? 'live_stream.changed' : 'live_stream.scheduled');
        });
    }

    /** Live now, ended, or called off. */
    public function setStatus(User $by, LiveStream $l, string $to): LiveStream
    {
        if (! $this->mayManage($by, $l->unit)) {
            throw new MediaException('You may not do that here.');
        }
        $allowed = ['live' => ['scheduled'], 'ended' => ['live'], 'cancelled' => ['scheduled']][$to] ?? null;
        if ($allowed === null || ! in_array($l->status, $allowed, true)) {
            throw new MediaException(match ($to) {
                'live' => 'Only a live service still to come can go live.',
                'ended' => 'Only a live service that is live can end.',
                'cancelled' => 'Only a live service still to come can be called off.',
                default => 'Choose live, ended or called off.',
            });
        }
        $l->status = $to;
        if ($to === 'live') {
            $l->went_live_at = now();
        }
        if ($to === 'ended') {
            $l->ended_at = now();
        }

        return $this->recorder->transaction(fn () => $this->recorder->save($by->actor(), $l, 'live_stream.'.$to));
    }

    /**
     * Keep an ended live service as a sermon: its title, place and day, with the recording. With YouTube the live
     * video stays at the same address; with Cloudflare or Mux the recording has its own id, which can be pasted here.
     *
     * @param  array<string, mixed>  $d  speaker, speaker_member_id, scripture, series_id, video, is_published
     */
    public function keepAsSermon(User $by, LiveStream $l, array $d): Sermon
    {
        if ($l->status !== 'ended') {
            throw new MediaException('End the live service first.');
        }
        if ($l->sermon_id) {
            throw new MediaException('It is already kept as a sermon.');
        }
        $video = filled($d['video'] ?? null) ? $d['video'] : $l->source_ref;

        return $this->recorder->transaction(function () use ($by, $l, $d, $video) {
            $sermon = $this->saveSermon($by, null, $l->unit, ['title' => $d['title'] ?? $l->title, 'preached_on' => ($l->went_live_at ?? $l->starts_at)->toDateString()] + $d
                + ['video_provider' => $l->provider, 'video' => $video]);
            $l->sermon_id = $sermon->id;
            $this->recorder->save($by->actor(), $l, 'live_stream.kept_as_sermon');

            return $sermon;
        });
    }

    // ---- Helpers --------------------------------------------------------------------------------------------------

    /** @return array{0: ?string, 1: ?string, 2: ?string} provider, id, Cloudflare address found in the link */
    private function video(mixed $provider, mixed $pasted): array
    {
        $provider = (string) ($provider ?? '');
        $pasted = trim((string) ($pasted ?? ''));
        if ($provider === '' && $pasted === '') {
            return [null, null, null];
        }
        if (! isset(Player::PROVIDERS[$provider])) {
            throw new MediaException('Choose YouTube, Cloudflare Stream or Mux.');
        }
        if ($pasted === '') {
            throw new MediaException('Paste the link to the video.');
        }
        $p = Player::parse($provider, $pasted);

        return [$provider, $p['ref'], $p['cloudflare_code']];
    }

    /** A Cloudflare link carries the church's Cloudflare address: kept the first time, so the player can be built. */
    private function rememberCloudflare(User $by, ?string $code): void
    {
        if (! $code) {
            return;
        }
        $s = $this->settings($by->church_id);
        if (! $s->cloudflare_code) {
            $s->cloudflare_code = $code;
            $this->recorder->save($by->actor(), $s, 'media.settings_changed');
        }
    }

    private function mustWide(User $by): void
    {
        if (! $this->authz->allows($by, 'media.manage')) {
            throw new MediaException('Only someone who runs media for the whole church may change this.');
        }
    }

    private function day(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse((string) $v)->toDateString();
        } catch (Throwable) {
            throw new MediaException('Check the date.');
        }
    }
}
