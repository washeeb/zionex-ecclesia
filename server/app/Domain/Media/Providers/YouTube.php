<?php

namespace App\Domain\Media\Providers;

use App\Domain\Media\MediaException;
use Carbon\CarbonInterface;

/**
 * YouTube Live through the church's own channel: a broadcast (the video people watch) bound to a stream (where the
 * video is sent). The church connects its channel once (OAuth, offline access); Zoe keeps the refresh token and gets
 * a short-lived access token for each call. The broadcast starts and stops itself when the video arrives and stops.
 */
final class YouTube extends StreamProvider
{
    public const AUTH = 'https://accounts.google.com/o/oauth2/v2/auth';

    public const TOKEN = 'https://oauth2.googleapis.com/token';

    public const SCOPE = 'https://www.googleapis.com/auth/youtube';

    private const API = 'https://youtube.googleapis.com/youtube/v3';

    private ?string $access = null;

    /** @param array<string, string> $keys */
    public function __construct(array $keys, private readonly string $privacy = 'public')
    {
        parent::__construct($keys);
    }

    /** Where to send the person to connect the channel. */
    public static function connectUrl(string $clientId, string $redirect, string $state): string
    {
        return self::AUTH.'?'.http_build_query(['client_id' => $clientId, 'redirect_uri' => $redirect, 'response_type' => 'code', 'scope' => self::SCOPE,
            'access_type' => 'offline', 'prompt' => 'consent', 'include_granted_scopes' => 'true', 'state' => $state]);
    }

    /** Swap the code Google sent back for a refresh token. */
    public function refreshTokenFor(string $code, string $redirect): string
    {
        $r = $this->ok(fn () => $this->http()->asForm()->post(self::TOKEN, ['code' => $code, 'client_id' => $this->keys['client_id'],
            'client_secret' => $this->keys['client_secret'], 'redirect_uri' => $redirect, 'grant_type' => 'authorization_code']), 'connecting the channel');
        $token = (string) $r->json('refresh_token');
        if ($token === '') {
            throw new MediaException('Google did not give lasting access. Remove Zoe from the Google account\'s connected apps, then connect again.');
        }

        return $token;
    }

    private function yt()
    {
        if ($this->access === null) {
            $r = $this->ok(fn () => $this->http()->asForm()->post(self::TOKEN, ['grant_type' => 'refresh_token', 'refresh_token' => $this->keys['refresh_token'] ?? '',
                'client_id' => $this->keys['client_id'], 'client_secret' => $this->keys['client_secret']]), 'signing in to YouTube');
            $this->access = (string) $r->json('access_token');
        }

        return $this->http()->withToken($this->access);
    }

    public function create(string $title, CarbonInterface $startsAt): MadeStream
    {
        $title = mb_substr(str_replace(['<', '>'], '', $title), 0, 100);
        $b = $this->ok(fn () => $this->yt()->post(self::API.'/liveBroadcasts?part=snippet,status,contentDetails', [
            'snippet' => ['title' => $title, 'scheduledStartTime' => $startsAt->copy()->utc()->format('Y-m-d\TH:i:s\Z')],
            'status' => ['privacyStatus' => $this->privacy, 'selfDeclaredMadeForKids' => false],
            'contentDetails' => ['enableAutoStart' => true, 'enableAutoStop' => true, 'enableEmbed' => true, 'monitorStream' => ['enableMonitorStream' => false]],
        ]), 'setting up the broadcast');
        $broadcast = (string) $b->json('id');
        $s = $this->ok(fn () => $this->yt()->post(self::API.'/liveStreams?part=snippet,cdn,contentDetails', [
            'snippet' => ['title' => $title], 'cdn' => ['ingestionType' => 'rtmp', 'resolution' => 'variable', 'frameRate' => 'variable'],
            'contentDetails' => ['isReusable' => false],
        ]), 'setting up the stream');
        $stream = (string) $s->json('id');
        $url = (string) ($s->json('cdn.ingestionInfo.rtmpsIngestionAddress') ?: $s->json('cdn.ingestionInfo.ingestionAddress'));
        $key = (string) $s->json('cdn.ingestionInfo.streamName');
        if ($broadcast === '' || $stream === '' || $url === '' || $key === '') {
            throw new MediaException('YouTube did not give the stream address and key. Try again.');
        }
        $this->ok(fn () => $this->yt()->post(self::API.'/liveBroadcasts/bind?'.http_build_query(['id' => $broadcast, 'streamId' => $stream, 'part' => 'id'])),
            'joining the broadcast to the stream');

        return new MadeStream($broadcast, $stream, $url, $key);
    }

    /** It starts by itself when the video arrives; nothing to do. */
    public function goLive(string $sourceRef, string $providerStreamId): void {}

    /** Stop the broadcast if it has not stopped by itself. */
    public function end(string $sourceRef, string $providerStreamId): void
    {
        $r = $this->yt()->post(self::API.'/liveBroadcasts/transition?'.http_build_query(['id' => $sourceRef, 'broadcastStatus' => 'complete', 'part' => 'status']));
        // Already over (it stops itself when the video stops), or never started: nothing more to do.
        if ($r->failed() && ! in_array($r->json('error.errors.0.reason'), ['redundantTransition', 'invalidTransition'], true)) {
            $this->ok($r, 'ending the broadcast');
        }
    }

    /** The broadcast is the video, kept on the channel when it ends. */
    public function recording(string $sourceRef, string $providerStreamId): ?string
    {
        return $sourceRef;
    }

    public function check(): string
    {
        $r = $this->ok(fn () => $this->yt()->get(self::API.'/channels', ['part' => 'snippet', 'mine' => 'true']), 'checking the channel');
        $name = $r->json('items.0.snippet.title');

        return $name ? "Connected to the YouTube channel {$name}." : 'YouTube answered, but the account has no channel: create one on YouTube first.';
    }

    protected function name(): string
    {
        return 'YouTube';
    }
}
