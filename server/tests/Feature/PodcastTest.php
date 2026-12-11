<?php

use App\Models\PodcastEpisode;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

// Part 10c: the podcast, kept by Zoe (audio and the RSS feed) or through a podcast host.

it('stays shut unless the licence names media and the church opens it', function () {
    [, $owner] = churchWithAssemblies(['features' => ['inventory']]);
    $this->actingAs($owner)->getJson('/api/podcast')->assertForbidden();
    auth()->logout();
    $this->get('/podcast/feed.xml')->assertNotFound();
    $this->get('/podcast')->assertNotFound();
});

it('keeps episodes, writes the feed Apple and Spotify read, and serves the audio in ranges', function () {
    Storage::fake('podcast');
    [, $owner, , $lamashegu] = churchWithAssemblies(['features' => ['media']]);
    $media = staffWith($owner, 'media_team', $lamashegu, 'media@zoe.test');
    $this->actingAs($media)->getJson('/api/podcast')->assertForbidden(); // the podcast is church-wide

    $sermon = $this->actingAs($owner)->postJson('/api/sermons', ['unit_id' => $lamashegu->id, 'title' => 'Grace & truth', 'speaker' => 'Rev. Mensah',
        'scripture' => 'John 1:14', 'summary' => 'The Word became flesh.'])->json('id');
    $mp3 = fn () => UploadedFile::fake()->createWithContent('sermon.mp3', str_repeat('ID3 audio ', 2000));
    $this->actingAs($owner)->post('/api/podcast/episodes', ['audio' => UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonPath('message', 'Choose an MP3 or M4A audio file.');
    $one = $this->actingAs($owner)->post('/api/podcast/episodes', ['audio' => $mp3(), 'sermon_id' => $sermon, 'duration_seconds' => 1834, 'episode' => 1,
        'is_published' => '1'], ['Accept' => 'application/json'])->assertCreated()->json('id');
    $draft = $this->actingAs($owner)->post('/api/podcast/episodes', ['audio' => $mp3(), 'title' => 'Not yet'], ['Accept' => 'application/json'])->assertCreated()->json('id');
    $e = PodcastEpisode::query()->find($one);
    expect($e)->title->toBe('Grace & truth')->description->toBe("Rev. Mensah · John 1:14\n\nThe Word became flesh.")->audio_mime->toBe('audio/mpeg');
    Storage::disk('podcast')->assertExists($e->audio_path);

    // Opening the feed needs what Apple asks for, artwork included (square, 1400 to 3000 pixels).
    $settings = ['mode' => 'zoe', 'is_open' => true, 'title' => 'Grace Chapel Sermons', 'author' => 'Grace Chapel', 'description' => 'Sunday sermons <and> more',
        'category' => 'Religion & Spirituality', 'subcategory' => 'Christianity', 'owner_email' => 'podcast@example.test', 'apple_url' => 'https://podcasts.apple.com/x'];
    $this->actingAs($owner)->putJson('/api/podcast/settings', $settings)->assertStatus(422)->assertJsonPath('message', 'Before opening the feed, add the artwork.');
    $this->actingAs($owner)->post('/api/podcast/artwork', ['artwork' => UploadedFile::fake()->image('a.png', 1400, 1000)], ['Accept' => 'application/json'])->assertStatus(422);
    $this->actingAs($owner)->post('/api/podcast/artwork', ['artwork' => UploadedFile::fake()->image('a.png', 1400, 1400)], ['Accept' => 'application/json'])->assertOk();
    $this->actingAs($owner)->putJson('/api/podcast/settings', ['subcategory' => 'Cooking'] + $settings)->assertStatus(422);
    $this->actingAs($owner)->putJson('/api/podcast/settings', $settings)->assertOk();
    $this->actingAs($owner)->getJson('/api/podcast')->assertJsonPath('settings.has_artwork', true)->assertJsonPath('upload_wanted_bytes', 200 * 1024 * 1024)->assertJsonCount(2, 'episodes')
        ->assertJsonPath('feed_url', url('/podcast/feed.xml'));

    auth()->logout();
    $feed = $this->get('/podcast/feed.xml')->assertOk()->assertHeader('Content-Type', 'application/rss+xml; charset=UTF-8')->getContent();
    $xml = simplexml_load_string($feed);
    $it = $xml->channel->children('http://www.itunes.com/dtds/podcast-1.0.dtd');
    expect((string) $xml->channel->title)->toBe('Grace Chapel Sermons')->and((string) $xml->channel->description)->toBe('Sunday sermons <and> more')
        ->and((string) $it->owner->email)->toBe('podcast@example.test')->and((string) $it->category->attributes()->text)->toBe('Religion & Spirituality')
        ->and((string) $it->explicit)->toBe('false')->and(count($xml->channel->item))->toBe(1);
    $item = $xml->channel->item[0];
    expect((string) $item->title)->toBe('Grace & truth')->and((string) $item->enclosure['type'])->toBe('audio/mpeg')
        ->and((string) $item->enclosure['length'])->toBe((string) $e->audio_bytes)->and((string) $item->guid)->toBe('zoe-episode-'.$one)
        ->and((string) $item->children('http://www.itunes.com/dtds/podcast-1.0.dtd')->duration)->toBe('1834');
    $audio = (string) $item->enclosure['url'];
    expect($audio)->toBe(url("/podcast/audio/{$one}.mp3"));

    // The audio answers byte ranges; a draft and a wrong extension do not answer at all.
    $this->get("/podcast/audio/{$one}.mp3", ['Range' => 'bytes=0-99'])->assertStatus(206)->assertHeader('Content-Range', 'bytes 0-99/'.$e->audio_bytes);
    $this->get("/podcast/audio/{$one}.m4a")->assertNotFound();
    $this->get("/podcast/audio/{$draft}.mp3")->assertNotFound();
    $this->get('/podcast/artwork')->assertOk();
    $this->get('/podcast')->assertOk()->assertSee('Grace &amp; truth', false)->assertSee('Apple Podcasts')->assertDontSee('Not yet');

    // Publishing the draft adds it; removing an episode takes its file and keeps why in the audit trail.
    $this->actingAs($owner)->patchJson("/api/podcast/episodes/{$draft}", ['title' => 'Now ready', 'is_published' => true])->assertOk();
    auth()->logout();
    expect(count(simplexml_load_string($this->get('/podcast/feed.xml')->getContent())->channel->item))->toBe(2);
    $path = PodcastEpisode::query()->find($draft)->audio_path;
    $this->actingAs($owner)->deleteJson("/api/podcast/episodes/{$draft}", [])->assertStatus(422);
    $this->actingAs($owner)->deleteJson("/api/podcast/episodes/{$draft}", ['reason' => 'Recorded twice'])->assertOk();
    Storage::disk('podcast')->assertMissing($path);
    expect(DB::table('audit_events')->where('action', 'podcast_episode.removed')->count())->toBe(1);

    // Through a podcast host: no feed here, only the page with the links.
    $this->actingAs($owner)->putJson('/api/podcast/settings', ['mode' => 'host', 'spotify_url' => 'https://open.spotify.com/show/x', 'apple_url' => null] + $settings)->assertOk();
    auth()->logout();
    $this->get('/podcast/feed.xml')->assertNotFound();
    $this->get('/podcast')->assertOk()->assertSee('Spotify')->assertDontSee('<audio', false);
});
