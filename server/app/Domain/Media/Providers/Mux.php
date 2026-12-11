<?php

namespace App\Domain\Media\Providers;

use App\Domain\Media\MediaException;
use Carbon\CarbonInterface;

/**
 * Mux live streams, public playback, each broadcast kept as a public asset. The live stream's playback id plays the
 * broadcast; the recording is the newest asset, with its own playback id.
 */
final class Mux extends StreamProvider
{
    private const API = 'https://api.mux.com/video/v1';

    public const INGEST = 'rtmps://global-live.mux.com:443/app';

    private function mux()
    {
        return $this->http()->withBasicAuth($this->keys['token_id'], $this->keys['token_secret']);
    }

    public function create(string $title, CarbonInterface $startsAt): MadeStream
    {
        $r = $this->ok(fn () => $this->mux()->post(self::API.'/live-streams', ['playback_policies' => ['public'],
            'new_asset_settings' => ['playback_policies' => ['public']], 'meta' => ['title' => mb_substr($title, 0, 100)]]), 'setting up the live stream');
        $id = (string) $r->json('data.id');
        $key = (string) $r->json('data.stream_key');
        $playback = collect((array) $r->json('data.playback_ids'))->firstWhere('policy', 'public')['id'] ?? null;
        if ($id === '' || $key === '' || ! $playback) {
            throw new MediaException('Mux did not give the stream key and playback id. Try again.');
        }

        return new MadeStream((string) $playback, $id, self::INGEST, $key);
    }

    public function end(string $sourceRef, string $providerStreamId): void
    {
        $this->ok(fn () => $this->mux()->put(self::API.'/live-streams/'.rawurlencode($providerStreamId).'/complete'), 'ending the live stream');
    }

    public function recording(string $sourceRef, string $providerStreamId): ?string
    {
        $r = $this->ok(fn () => $this->mux()->get(self::API.'/live-streams/'.rawurlencode($providerStreamId)), 'looking for the recording');
        $asset = collect((array) $r->json('data.recent_asset_ids'))->last();
        if (! $asset) {
            return null;
        }
        $a = $this->ok(fn () => $this->mux()->get(self::API.'/assets/'.rawurlencode((string) $asset)), 'looking for the recording');

        return collect((array) $a->json('data.playback_ids'))->firstWhere('policy', 'public')['id'] ?? null;
    }

    public function check(): string
    {
        $this->ok(fn () => $this->mux()->get(self::API.'/live-streams', ['limit' => 1]), 'checking the keys');

        return 'Mux answered: the keys work.';
    }

    protected function name(): string
    {
        return 'Mux';
    }
}
