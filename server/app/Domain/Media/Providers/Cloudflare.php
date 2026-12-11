<?php

namespace App\Domain\Media\Providers;

use App\Domain\Media\MediaException;
use Carbon\CarbonInterface;

/**
 * Cloudflare Stream live inputs. One live input per live service, recorded automatically. The player plays the live
 * input's id: it shows the broadcast while live and "Stream has not started" before. The recording is a video of its own.
 */
final class Cloudflare extends StreamProvider
{
    private function base(): string
    {
        return 'https://api.cloudflare.com/client/v4/accounts/'.rawurlencode($this->keys['account_id']).'/stream';
    }

    private function cf()
    {
        return $this->http()->withToken($this->keys['api_token']);
    }

    public function create(string $title, CarbonInterface $startsAt): MadeStream
    {
        $r = $this->ok(fn () => $this->cf()->post($this->base().'/live_inputs', ['meta' => ['name' => mb_substr($title, 0, 100)], 'recording' => ['mode' => 'automatic']]),
            'setting up the live stream');
        $uid = (string) $r->json('result.uid');
        $url = (string) $r->json('result.rtmps.url');
        $key = (string) $r->json('result.rtmps.streamKey');
        if ($uid === '' || $url === '' || $key === '') {
            throw new MediaException('Cloudflare did not give the stream address and key. Try again.');
        }
        $code = preg_match('~(customer-[a-z0-9]{6,40})\.cloudflarestream\.com~', (string) $r->json('result.playback.hls'), $m) ? $m[1] : null;

        return new MadeStream($uid, $uid, $url, $key, $code);
    }

    public function recording(string $sourceRef, string $providerStreamId): ?string
    {
        $r = $this->ok(fn () => $this->cf()->get($this->base().'/live_inputs/'.rawurlencode($providerStreamId).'/videos'), 'looking for the recording');
        $ready = collect((array) $r->json('result'))->first(fn ($v) => ($v['status']['state'] ?? null) === 'ready');

        return $ready['uid'] ?? null;
    }

    public function check(): string
    {
        $this->ok(fn () => $this->cf()->get($this->base().'/live_inputs'), 'checking the keys');

        return 'Cloudflare Stream answered: the keys work.';
    }

    protected function name(): string
    {
        return 'Cloudflare';
    }
}
