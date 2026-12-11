<?php

use App\Domain\Media\Media;
use App\Models\LiveStream;
use App\Models\PodcastSetting;
use App\Models\Sermon;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

// Part 10d: the church's own media server (MediaMTX) and the live cast. The media server is faked; its answers follow
// its documentation (authentication, playback and control API pages).

function ownServerChurch($test): array
{
    [$church, $owner, , $lamashegu] = churchWithAssemblies(['features' => ['media']]);
    $test->actingAs($owner)->putJson('/api/media/stream-settings', ['stream_provider' => 'own', 'keys' => ['hls_url' => 'https://live.grace.test',
        'rtmp_url' => 'rtmp://live.grace.test']])->assertOk();

    return [$church, $owner, $lamashegu];
}

function ownAuth($test, array $body)
{
    return $test->postJson('/media/own/auth', $body + ['ip' => '127.0.0.1', 'id' => null, 'token' => '', 'userAgent' => '']);
}

it('sets the media server up: addresses checked, a token made, the lines for mediamtx.yml given', function () {
    [$church, $owner, $lamashegu] = churchWithAssemblies(['features' => ['media']]);
    $this->actingAs($owner)->putJson('/api/media/stream-settings', ['stream_provider' => 'own', 'keys' => ['hls_url' => 'http://live.grace.test', 'rtmp_url' => 'rtmp://x']])
        ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'https://'));
    $this->actingAs($owner)->putJson('/api/media/stream-settings', ['stream_provider' => 'own', 'keys' => ['hls_url' => 'https://live.grace.test', 'rtmp_url' => 'https://x']])
        ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'rtmp://'));
    $this->actingAs($owner)->putJson('/api/media/stream-settings', ['stream_provider' => 'own', 'keys' => ['hls_url' => 'https://live.grace.test', 'rtmp_url' => 'rtmp://live.grace.test']])
        ->assertOk();
    $s = $this->actingAs($owner)->getJson('/api/media/options')->assertJsonPath('stream.ready', true)->assertJsonPath('stream.keys.playback_url.value', 'http://127.0.0.1:9996')
        ->json('stream');
    expect($s['own_config'])->toContain('authMethod: http')->toContain('authHTTPAddress: '.url('/media/own/auth'))->toContain('record: yes')->toContain('moq: no');
    $token = DB::table('media_settings')->value('credentials');
    expect($token)->not->toContain('127.0.0.1'); // encrypted
    $plain = app(Media::class)->settings($church->id)->credentials['token'];
    expect(strlen($plain))->toBe(48)->and(json_encode($s))->not->toContain($plain)
        ->and(DB::table('audit_events')->get()->toJson())->not->toContain($plain);

    Http::fake(['127.0.0.1:9997/v3/paths/list' => fn (HttpRequest $r) => $r->hasHeader('Authorization', 'Basic '.base64_encode('zoe:'.$plain))
        ? Http::response(['itemCount' => 1, 'pageCount' => 1, 'items' => [['name' => 'live/x']]]) : Http::response('', 401)]);
    $this->actingAs($owner)->postJson('/api/media/stream-settings/check')->assertOk()->assertJsonPath('message', 'The media server answered: 1 stream coming in now.');
});

it('lets only the right key stream, viewers watch while the pages are open, and Zoe fetch recordings', function () {
    [$church, $owner, $lamashegu] = ownServerChurch($this);
    $id = $this->actingAs($owner)->postJson('/api/live', ['unit_id' => $lamashegu->id, 'title' => 'Sunday service', 'starts_at' => now()->addHour()->toIso8601String(),
        'make' => true])->assertCreated()->json('id');
    $key = $this->actingAs($owner)->getJson("/api/live/{$id}/key")->assertOk()->json();
    expect($key['ingest_url'])->toBe('rtmp://live.grace.test/live')->and($key['stream_key'])->toMatch('~^[a-z0-9]{16}\?user=zoe&pass=[a-f0-9]{32}$~');
    $l = LiveStream::query()->find($id);
    $path = $l->source_ref;
    parse_str(explode('?', $key['stream_key'])[1], $q);

    // RTMP puts the details in the query of the address.
    ownAuth($this, ['action' => 'publish', 'path' => $path, 'protocol' => 'rtmp', 'user' => '', 'password' => '', 'query' => 'user=zoe&pass='.$q['pass']])->assertOk();
    ownAuth($this, ['action' => 'publish', 'path' => $path, 'protocol' => 'rtmp', 'user' => 'zoe', 'password' => $q['pass'], 'query' => ''])->assertOk();
    ownAuth($this, ['action' => 'publish', 'path' => $path, 'protocol' => 'rtmp', 'user' => 'zoe', 'password' => str_repeat('0', 32), 'query' => ''])->assertUnauthorized();
    ownAuth($this, ['action' => 'publish', 'path' => 'live/somethingelse1', 'protocol' => 'rtmp', 'user' => 'zoe', 'password' => $q['pass'], 'query' => ''])->assertUnauthorized();

    // Watching: only while the public pages are open.
    ownAuth($this, ['action' => 'read', 'path' => $path, 'protocol' => 'hls', 'user' => '', 'password' => '', 'query' => ''])->assertUnauthorized();
    $this->actingAs($owner)->putJson('/api/media/settings', ['public_pages' => true])->assertOk();
    ownAuth($this, ['action' => 'read', 'path' => $path, 'protocol' => 'hls', 'user' => '', 'password' => '', 'query' => ''])->assertOk();
    // The watch page plays the media server's player page once it is live.
    $this->actingAs($owner)->postJson("/api/live/{$id}/live")->assertOk();
    $this->get('/watch')->assertOk()->assertSee('https://live.grace.test/'.$path.'/"', false);

    // Recordings and the control API: only Zoe, with its token.
    $token = app(Media::class)->settings($church->id)->credentials['token'];
    ownAuth($this, ['action' => 'playback', 'path' => $path, 'protocol' => '', 'user' => 'zoe', 'password' => $token, 'query' => ''])->assertOk();
    ownAuth($this, ['action' => 'playback', 'path' => $path, 'protocol' => '', 'user' => 'zoe', 'password' => 'guess', 'query' => ''])->assertUnauthorized();
    ownAuth($this, ['action' => 'api', 'path' => '', 'protocol' => '', 'user' => '', 'password' => '', 'query' => ''])->assertUnauthorized();

    // Ended: the key no longer streams, and nobody watches.
    $this->actingAs($owner)->postJson("/api/live/{$id}/ended")->assertOk();
    ownAuth($this, ['action' => 'publish', 'path' => $path, 'protocol' => 'rtmp', 'user' => 'zoe', 'password' => $q['pass'], 'query' => ''])->assertUnauthorized();
    ownAuth($this, ['action' => 'read', 'path' => $path, 'protocol' => 'hls', 'user' => '', 'password' => '', 'query' => ''])->assertUnauthorized();

    // Kept as a sermon: the recording is fetched into Zoe as one MP4 covering every part, and plays with byte ranges.
    Storage::fake('media');
    $mp4 = str_repeat('v', 5000);
    Http::fake([
        '127.0.0.1:9996/list*' => fn (HttpRequest $r) => $r->hasHeader('Authorization', 'Basic '.base64_encode('zoe:'.$token)) ? Http::response([
            ['start' => '2026-12-13T09:00:00Z', 'duration' => 3600.0, 'url' => 'x'], ['start' => '2026-12-13T10:00:05Z', 'duration' => 1200.5, 'url' => 'y']]) : Http::response('', 401),
        '127.0.0.1:9996/get*' => fn (HttpRequest $r) => str_contains($r->url(), 'start=2026-12-13T09%3A00%3A00Z') && str_contains($r->url(), 'duration=4805.5')
            && str_contains($r->url(), 'format=mp4') && str_contains($r->url(), 'path='.rawurlencode($path)) ? Http::response($mp4) : Http::response('', 400),
    ]);
    $sermon = $this->actingAs($owner)->postJson("/api/live/{$id}/keep", ['speaker' => 'Pastor Kofi', 'is_published' => true])->assertCreated()->json('id');
    $s = Sermon::query()->find($sermon);
    expect($s->video_provider)->toBe('own')->and($s->recording_path)->toBe("recordings/{$sermon}.mp4")->and($s->recording_bytes)->toBe(5000)->and($s->recording_note)->toBeNull();
    $this->actingAs($owner)->getJson("/api/sermons/{$sermon}")->assertJsonPath('file_url', url("/api/sermons/{$sermon}/video.mp4"))->assertJsonPath('embed', null);
    $this->actingAs($owner)->get("/api/sermons/{$sermon}/video.mp4", ['Range' => 'bytes=0-99'])->assertStatus(206);
    $this->get("/sermons/{$sermon}")->assertOk()->assertSee('<video', false);
    $this->get("/sermons/{$sermon}/video.mp4", ['Range' => 'bytes=100-199'])->assertStatus(206)->assertHeader('Content-Range', 'bytes 100-199/5000');
    // Editing the sermon keeps its recording.
    $this->actingAs($owner)->patchJson("/api/sermons/{$sermon}", ['unit_id' => $lamashegu->id, 'title' => 'Sunday: grace', 'speaker' => 'Pastor Kofi',
        'video_provider' => 'own', 'is_published' => true])->assertOk();
    expect(Sermon::query()->find($sermon))->video_ref->toBe($path)->recording_path->toBe("recordings/{$sermon}.mp4");
});

it('leaves a note when the recording cannot be fetched, and fetches again on request', function () {
    [, $owner, $lamashegu] = ownServerChurch($this);
    Storage::fake('media');
    $id = $this->actingAs($owner)->postJson('/api/live', ['unit_id' => $lamashegu->id, 'title' => 'Midweek', 'starts_at' => now()->toIso8601String(), 'make' => true])->json('id');
    $this->actingAs($owner)->postJson("/api/live/{$id}/live")->assertOk();
    $this->actingAs($owner)->postJson("/api/live/{$id}/ended")->assertOk();
    $server = 'empty';
    $part = [['start' => '2026-12-13T19:00:00Z', 'duration' => 60.0, 'url' => 'x']];
    Http::fake([
        '127.0.0.1:9996/list*' => function () use (&$server, $part) {
            return Http::response($server === 'empty' ? [] : $part);
        },
        '127.0.0.1:9996/get*' => function () use (&$server) {
            return $server === 'works' ? Http::response('mp4data') : Http::response('', 500);
        },
    ]);
    $this->actingAs($owner)->postJson("/api/live/{$id}/keep", ['speaker' => 'Elder Ama'])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'no recording'));

    $server = 'refuses';
    $sermon = $this->actingAs($owner)->postJson("/api/live/{$id}/keep", ['speaker' => 'Elder Ama'])->assertCreated()->json('id');
    $this->actingAs($owner)->getJson("/api/sermons/{$sermon}")->assertJsonPath('file_url', null)->assertJsonPath('recording_note', fn ($n) => str_contains($n, 'refused'));
    Storage::disk('media')->assertMissing("recordings/{$sermon}.mp4.part");

    $server = 'works';
    $this->actingAs($owner)->postJson("/api/sermons/{$sermon}/fetch-recording")->assertOk();
    $this->actingAs($owner)->getJson("/api/sermons/{$sermon}")->assertJsonPath('recording_note', null)->assertJsonPath('file_url', url("/api/sermons/{$sermon}/video.mp4"));
    $this->actingAs($owner)->postJson("/api/sermons/{$sermon}/fetch-recording")->assertStatus(422); // nothing left to fetch
});

it('puts the live cast on the listen page, the watch page and the podcast feed', function () {
    [, $owner, $lamashegu] = churchWithAssemblies(['features' => ['media']]);
    $this->actingAs($owner)->putJson('/api/media/settings', ['public_pages' => true, 'listen_url' => 'http://radio.grace.test/live'])->assertStatus(422);
    $this->actingAs($owner)->postJson('/api/live', ['unit_id' => $lamashegu->id, 'title' => 'X', 'starts_at' => now()->toIso8601String(),
        'provider' => 'youtube', 'source' => 'https://youtu.be/abcDEF12345', 'live_cast' => true])->assertStatus(422)
        ->assertJsonPath('message', 'Set the live audio address in the public pages settings first.');
    $this->actingAs($owner)->putJson('/api/media/settings', ['public_pages' => true, 'listen_url' => 'https://radio.grace.test/live', 'listen_type' => 'audio/aac'])->assertOk();
    $this->get('/listen')->assertOk()->assertSee('Nothing is live right now', false)->assertSee('src="https://radio.grace.test/live"', false);

    $id = $this->actingAs($owner)->postJson('/api/live', ['unit_id' => $lamashegu->id, 'title' => 'Sunday service', 'starts_at' => now()->addMinutes(30)->toIso8601String(),
        'provider' => 'youtube', 'source' => 'https://youtu.be/abcDEF12345', 'live_cast' => true])->assertCreated()->json('id');
    $this->actingAs($owner)->getJson('/api/live')->assertJsonPath('rows.0.live_cast', true)->assertJsonPath('can_cast', true);

    // The podcast feed, once open, announces it as a live item.
    Storage::fake('podcast');
    $podcast = app(PodcastSetting::class)->newQuery()->getModel()->forceFill(['church_id' => $owner->church_id, 'mode' => 'zoe', 'is_open' => true,
        'title' => 'Grace Sermons', 'author' => 'Grace', 'description' => 'Sermons', 'owner_email' => 'p@grace.test', 'artwork_path' => 'artwork.png',
        'category' => 'Religion & Spirituality', 'language' => 'en']);
    $podcast->save();
    $xml = simplexml_load_string($this->get('/podcast/feed.xml')->assertOk()->getContent());
    $live = $xml->channel->children('https://podcastindex.org/namespace/1.0')->liveItem;
    expect((string) $live->attributes()->status)->toBe('pending')->and((string) $live->children()->title)->toBe('Sunday service')
        ->and((string) $live->children()->enclosure->attributes()->url)->toBe('https://radio.grace.test/live')
        ->and((string) $live->children()->enclosure->attributes()->type)->toBe('audio/aac')
        ->and((string) $live->children()->guid)->toBe('zoe-live-'.$id);

    $this->actingAs($owner)->postJson("/api/live/{$id}/live")->assertOk();
    $this->get('/listen')->assertSee('Live now', false)->assertSee('Sunday service', false);
    $this->get('/watch')->assertSee('Listen only', false);
    $this->get('/podcast')->assertSee('Live now: Sunday service', false);
    $xml = simplexml_load_string($this->get('/podcast/feed.xml')->getContent());
    expect((string) $xml->channel->children('https://podcastindex.org/namespace/1.0')->liveItem->attributes()->status)->toBe('live');
});
