<?php

use App\Models\LiveStream;
use App\Models\Sermon;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

// Part 10b: Zoe sets live streams up with the church's provider. The providers are faked; their answers follow
// their own documentation.

function streamingChurch(): array
{
    [$church, $owner, , $lamashegu] = churchWithAssemblies(['features' => ['media']]);

    return [$church, $owner, $lamashegu];
}

function scheduleMade($test, $owner, $lamashegu): string
{
    return $test->actingAs($owner)->postJson('/api/live', ['unit_id' => $lamashegu->id, 'title' => 'Sunday service', 'starts_at' => now()->addHour()->toIso8601String(),
        'make' => true])->assertCreated()->json('id');
}

it('keeps the keys secret: never shown back, never in the audit trail', function () {
    [, $owner, $lamashegu] = streamingChurch();
    $this->actingAs($owner)->postJson('/api/live', ['unit_id' => $lamashegu->id, 'title' => 'X', 'starts_at' => now()->toIso8601String(), 'make' => true])->assertStatus(422);
    $this->actingAs($owner)->putJson('/api/media/stream-settings', ['stream_provider' => 'cloudflare', 'keys' => ['account_id' => 'acc123', 'api_token' => 'cf-secret-token']])->assertOk();
    $this->actingAs($owner)->getJson('/api/media/options')->assertJsonPath('stream.ready', true)->assertJsonPath('stream.keys.account_id.value', 'acc123')
        ->assertJsonPath('stream.keys.api_token.set', true)->assertJsonPath('stream.keys.api_token.value', null)->assertJsonMissing(['cf-secret-token']);
    // A blank key keeps the saved one.
    $this->actingAs($owner)->putJson('/api/media/stream-settings', ['stream_provider' => 'cloudflare', 'keys' => ['account_id' => 'acc123', 'api_token' => '']])->assertOk();
    $this->actingAs($owner)->getJson('/api/media/options')->assertJsonPath('stream.ready', true);
    expect(DB::table('audit_events')->get()->toJson().DB::table('outbox_events')->get()->toJson())->not->toContain('cf-secret-token');
    expect(DB::table('media_settings')->value('credentials'))->not->toContain('cf-secret-token'); // encrypted
    // Only church-wide media people change it.
    $media = staffWith($owner, 'media_team', $lamashegu, 'media@zoe.test');
    $this->actingAs($media)->putJson('/api/media/stream-settings', ['stream_provider' => 'mux'])->assertStatus(422);
    $this->actingAs($media)->getJson('/api/media/options')->assertJsonPath('stream.keys', []);
});

it('sets a live stream up on Cloudflare, plays the live input, and keeps the recording', function () {
    [, $owner, $lamashegu] = streamingChurch();
    $this->actingAs($owner)->putJson('/api/media/stream-settings', ['stream_provider' => 'cloudflare', 'keys' => ['account_id' => 'acc123', 'api_token' => 'cf-token']])->assertOk();
    $input = str_repeat('a', 32);
    $video = str_repeat('b', 32);
    Http::fake([
        'api.cloudflare.com/client/v4/accounts/acc123/stream/live_inputs' => fn (HttpRequest $r) => $r->method() === 'POST' && $r->hasHeader('Authorization', 'Bearer cf-token')
            && $r['recording']['mode'] === 'automatic' ? Http::response(['success' => true, 'result' => ['uid' => $input,
                'rtmps' => ['url' => 'rtmps://live.cloudflare.com:443/live/', 'streamKey' => 'cf-stream-key'],
                'playback' => ['hls' => "https://customer-ab12cd34.cloudflarestream.com/{$input}/manifest/video.m3u8"]]], 201) : Http::response(['success' => true, 'result' => []]),
        "api.cloudflare.com/client/v4/accounts/acc123/stream/live_inputs/{$input}/videos" => Http::sequence()
            ->push(['success' => true, 'result' => [['uid' => $video, 'status' => ['state' => 'live-inprogress']]]])
            ->push(['success' => true, 'result' => [['uid' => $video, 'status' => ['state' => 'ready']]]]),
    ]);
    $this->actingAs($owner)->postJson('/api/media/stream-settings/check')->assertOk()->assertJsonPath('message', 'Cloudflare Stream answered: the keys work.');
    $id = scheduleMade($this, $owner, $lamashegu);
    $row = $this->actingAs($owner)->getJson('/api/live')->assertJsonPath('can_make', true)->json('rows.0');
    expect($row)->made_by_zoe->toBeTrue()->ingest_url->toBe('rtmps://live.cloudflare.com:443/live/')->playable->toBeTrue();
    expect(json_encode($row))->not->toContain('cf-stream-key');
    $this->actingAs($owner)->getJson("/api/live/{$id}/key")->assertJsonPath('stream_key', 'cf-stream-key');
    expect(DB::table('live_streams')->value('stream_key'))->not->toBe('cf-stream-key');
    expect(DB::table('audit_events')->get()->toJson().DB::table('outbox_events')->get()->toJson())->not->toContain('cf-stream-key');
    $secretary = staffWith($owner, 'secretary', $lamashegu, 'sec@zoe.test');
    $this->actingAs($secretary)->getJson("/api/live/{$id}/key")->assertNotFound();

    $this->actingAs($owner)->postJson("/api/live/{$id}/live")->assertOk();
    $this->actingAs($owner)->postJson("/api/live/{$id}/ended")->assertOk();
    // Not ready the first time; then the recording's own id.
    $this->actingAs($owner)->postJson("/api/live/{$id}/keep", ['speaker' => 'Rev. Mensah'])->assertStatus(422)
        ->assertJsonPath('message', 'The recording is not ready yet. Try again in a minute or two.');
    $sermon = $this->actingAs($owner)->postJson("/api/live/{$id}/keep", ['speaker' => 'Rev. Mensah'])->assertCreated()->json('id');
    expect(Sermon::query()->find($sermon))->video_provider->toBe('cloudflare')->video_ref->toBe($video);
});

it('sets a live stream up on Mux, ends it there, and keeps the recording', function () {
    [, $owner, $lamashegu] = streamingChurch();
    $this->actingAs($owner)->putJson('/api/media/stream-settings', ['stream_provider' => 'mux', 'keys' => ['token_id' => 'tid', 'token_secret' => 'tsecret']])->assertOk();
    Http::fake([
        'api.mux.com/video/v1/live-streams' => fn (HttpRequest $r) => $r->hasHeader('Authorization', 'Basic '.base64_encode('tid:tsecret'))
            ? Http::response(['data' => ['id' => 'LS123', 'stream_key' => 'mux-key', 'status' => 'idle', 'playback_ids' => [['id' => 'PLAYlive0001', 'policy' => 'public']]]], 201)
            : Http::response(['error' => ['messages' => ['Unauthorized']]], 401),
        'api.mux.com/video/v1/live-streams/LS123/complete' => Http::response(['data' => ['id' => 'LS123']]),
        'api.mux.com/video/v1/live-streams/LS123' => Http::response(['data' => ['id' => 'LS123', 'recent_asset_ids' => ['A1', 'A2']]]),
        'api.mux.com/video/v1/assets/A2' => Http::response(['data' => ['id' => 'A2', 'playback_ids' => [['id' => 'PLAYasset002', 'policy' => 'public']]]]),
    ]);
    $id = scheduleMade($this, $owner, $lamashegu);
    expect(LiveStream::query()->find($id))->provider->toBe('mux')->source_ref->toBe('PLAYlive0001')->ingest_url->toBe('rtmps://global-live.mux.com:443/app');
    $this->actingAs($owner)->postJson("/api/live/{$id}/live")->assertOk();
    $this->actingAs($owner)->postJson("/api/live/{$id}/ended")->assertOk();
    Http::assertSent(fn (HttpRequest $r) => $r->method() === 'PUT' && str_ends_with($r->url(), '/live-streams/LS123/complete'));
    $sermon = $this->actingAs($owner)->postJson("/api/live/{$id}/keep", ['speaker' => 'Rev. Mensah'])->assertCreated()->json('id');
    expect(Sermon::query()->find($sermon)->video_ref)->toBe('PLAYasset002');
});

it('refuses plainly when the provider says no, and saves nothing', function () {
    [, $owner, $lamashegu] = streamingChurch();
    $this->actingAs($owner)->putJson('/api/media/stream-settings', ['stream_provider' => 'mux', 'keys' => ['token_id' => 'tid', 'token_secret' => 'wrong']])->assertOk();
    Http::fake(['api.mux.com/*' => Http::response(['error' => ['type' => 'unauthorized', 'messages' => ['Invalid access token']]], 401)]);
    $this->actingAs($owner)->postJson('/api/live', ['unit_id' => $lamashegu->id, 'title' => 'Sunday service', 'starts_at' => now()->toIso8601String(), 'make' => true])
        ->assertStatus(422)->assertJsonPath('message', 'Mux refused while setting up the live stream: Invalid access token. Check the keys in the media settings.');
    expect(LiveStream::query()->count())->toBe(0);
});

it('connects the church\'s YouTube channel, then sets up a broadcast bound to a stream', function () {
    [, $owner, $lamashegu] = streamingChurch();
    $this->actingAs($owner)->putJson('/api/media/stream-settings', ['stream_provider' => 'youtube', 'keys' => ['client_id' => 'cid.apps.googleusercontent.com',
        'client_secret' => 'gsecret'], 'youtube_privacy' => 'unlisted'])->assertOk();
    $this->actingAs($owner)->getJson('/api/media/options')->assertJsonPath('stream.ready', false)->assertJsonPath('stream.youtube_connected', false);
    $url = $this->actingAs($owner)->postJson('/api/media/youtube/connect')->assertOk()->json('url');
    parse_str(parse_url($url, PHP_URL_QUERY), $q);
    expect($url)->toStartWith('https://accounts.google.com/o/oauth2/v2/auth?')->and($q)->toMatchArray(['access_type' => 'offline', 'prompt' => 'consent',
        'scope' => 'https://www.googleapis.com/auth/youtube', 'redirect_uri' => url('/api/media/youtube/callback')]);
    // A made-up answer (wrong state) is refused.
    $this->actingAs($owner)->get('/api/media/youtube/callback?state=nope&code=x')->assertRedirectContains('youtube_error=');

    Http::fake([
        'oauth2.googleapis.com/token' => fn (HttpRequest $r) => $r['grant_type'] === 'authorization_code'
            ? Http::response(['access_token' => 'at1', 'refresh_token' => 'rt-secret', 'expires_in' => 3599]) : Http::response(['access_token' => 'at2', 'expires_in' => 3599]),
        'youtube.googleapis.com/youtube/v3/channels*' => Http::response(['items' => [['snippet' => ['title' => 'Grace Chapel TV']]]]),
        'youtube.googleapis.com/youtube/v3/liveBroadcasts/bind*' => Http::response(['id' => 'vid12345678']),
        'youtube.googleapis.com/youtube/v3/liveBroadcasts/transition*' => Http::response(['error' => ['errors' => [['reason' => 'redundantTransition']]]], 403),
        'youtube.googleapis.com/youtube/v3/liveBroadcasts*' => Http::response(['id' => 'vid12345678', 'status' => ['lifeCycleStatus' => 'created']]),
        'youtube.googleapis.com/youtube/v3/liveStreams*' => Http::response(['id' => 'stream9', 'cdn' => ['ingestionInfo' => [
            'ingestionAddress' => 'rtmp://a.rtmp.youtube.com/live2', 'rtmpsIngestionAddress' => 'rtmps://a.rtmps.youtube.com/live2', 'streamName' => 'yt-key-1']]]),
    ]);
    $this->actingAs($owner)->withSession(['youtube_state' => 'st8'])->get('/api/media/youtube/callback?state=st8&code=abc')
        ->assertRedirect('/app/live?'.http_build_query(['youtube_ok' => 'Connected to the YouTube channel Grace Chapel TV.']));
    $this->actingAs($owner)->getJson('/api/media/options')->assertJsonPath('stream.ready', true)->assertJsonPath('stream.channel', 'Grace Chapel TV')
        ->assertJsonMissing(['rt-secret']);

    $id = scheduleMade($this, $owner, $lamashegu);
    expect(LiveStream::query()->find($id))->provider->toBe('youtube')->source_ref->toBe('vid12345678')->provider_stream_id->toBe('stream9')
        ->ingest_url->toBe('rtmps://a.rtmps.youtube.com/live2');
    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/liveBroadcasts?part=') && $r['status']['privacyStatus'] === 'unlisted'
        && $r['contentDetails']['enableAutoStart'] === true && $r->hasHeader('Authorization', 'Bearer at2'));
    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/liveBroadcasts/bind?') && str_contains($r->url(), 'streamId=stream9'));
    // Changing a stream Zoe set up keeps the provider's stream.
    $this->actingAs($owner)->patchJson("/api/live/{$id}", ['unit_id' => $lamashegu->id, 'title' => 'Sunday service (9 am)', 'starts_at' => now()->addHours(2)->toIso8601String()])->assertOk();
    expect(LiveStream::query()->find($id))->source_ref->toBe('vid12345678')->title->toBe('Sunday service (9 am)');
    $this->actingAs($owner)->postJson("/api/live/{$id}/live")->assertOk();
    // Already stopped by itself on YouTube: ending still works, nothing noted.
    $this->actingAs($owner)->postJson("/api/live/{$id}/ended")->assertOk();
    expect(LiveStream::query()->find($id)->provider_note)->toBeNull();
    $sermon = $this->actingAs($owner)->postJson("/api/live/{$id}/keep", ['speaker' => 'Rev. Mensah'])->assertCreated()->json('id');
    expect(Sermon::query()->find($sermon)->video_ref)->toBe('vid12345678');
    // A new Google client means connecting again.
    $this->actingAs($owner)->putJson('/api/media/stream-settings', ['stream_provider' => 'youtube', 'keys' => ['client_id' => 'other.apps.googleusercontent.com']])->assertOk();
    $this->actingAs($owner)->getJson('/api/media/options')->assertJsonPath('stream.youtube_connected', false);
});
