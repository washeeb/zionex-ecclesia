<?php

use App\Domain\Media\MediaFiles;
use App\Models\LiveStream;
use App\Models\MediaSetting;
use App\Models\PodcastEpisode;
use App\Models\Sermon;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\UnableToWriteFile;

// The church's own cloud storage (part 10) for podcast audio and recordings. The storage is a fake disk standing in
// for S3; the S3 driver's own signing is checked without the network (presigning happens on the server).

const CLOUD_KEYS = ['endpoint' => 'https://acc123.r2.cloudflarestorage.com', 'region' => 'auto', 'bucket' => 'grace-media', 'key' => 'AKIDEXAMPLE',
    'secret' => 'wJalrXUtnFEMIK7MDENGbPxRfiCYEXAMPLEKEY'];

function cloudChurch($test, string $where = 'cloud'): array
{
    [$church, $owner, , $lamashegu] = churchWithAssemblies(['features' => ['media']]);
    $test->actingAs($owner)->putJson('/api/media/file-storage', ['file_storage' => $where, 'keys' => CLOUD_KEYS])->assertOk();
    $cloud = Storage::fake(MediaFiles::DISK);
    $cloud->buildTemporaryUrlsUsing(fn (string $path, $expires) => 'https://cloud.test/'.$path.'?expires='.$expires->getTimestamp());

    return [$church, $owner, $lamashegu, $cloud];
}

function openPodcast($test, $owner): void
{
    Storage::fake('podcast');
    $test->actingAs($owner)->post('/api/podcast/artwork', ['artwork' => UploadedFile::fake()->image('a.png', 1400, 1400)], ['Accept' => 'application/json'])->assertOk();
    $test->actingAs($owner)->putJson('/api/podcast/settings', ['mode' => 'zoe', 'is_open' => true, 'title' => 'Grace Chapel Sermons', 'author' => 'Grace Chapel',
        'description' => 'Sunday sermons', 'category' => 'Religion & Spirituality', 'subcategory' => 'Christianity', 'owner_email' => 'podcast@example.test'])->assertOk();
}

function addEpisode($test, $owner, string $title = 'Grace'): string
{
    return $test->actingAs($owner)->post('/api/podcast/episodes', ['audio' => UploadedFile::fake()->createWithContent('s.mp3', str_repeat('ID3 audio ', 2000)),
        'title' => $title, 'is_published' => '1'], ['Accept' => 'application/json'])->assertCreated()->json('id');
}

it('saves the cloud storage: details checked, secrets never shown back or audited', function () {
    [, $owner, , $lamashegu] = churchWithAssemblies(['features' => ['media']]);
    $media = staffWith($owner, 'media_team', $lamashegu, 'media@zoe.test');
    $this->actingAs($media)->putJson('/api/media/file-storage', ['file_storage' => 'cloud', 'keys' => CLOUD_KEYS])->assertStatus(422); // church-wide only
    $this->actingAs($media)->getJson('/api/media/options')->assertJsonPath('storage', null);

    $this->actingAs($owner)->putJson('/api/media/file-storage', ['file_storage' => 'cloud', 'keys' => ['bucket' => 'grace-media']])
        ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'both keys'));
    $this->actingAs($owner)->putJson('/api/media/file-storage', ['file_storage' => 'cloud', 'keys' => ['endpoint' => 'http://acc.r2.example'] + CLOUD_KEYS])
        ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'https://'));
    $this->actingAs($owner)->putJson('/api/media/file-storage', ['file_storage' => 'cloud', 'keys' => ['bucket' => 'Grace Media!'] + CLOUD_KEYS])
        ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'bucket name'));
    $this->actingAs($owner)->putJson('/api/media/file-storage', ['file_storage' => 'cloud', 'keys' => CLOUD_KEYS])->assertOk();

    $s = $this->actingAs($owner)->getJson('/api/media/options')->assertJsonPath('storage.file_storage', 'cloud')->assertJsonPath('storage.ready', true)->json('storage');
    expect($s['keys']['bucket'])->toBe(['set' => true, 'value' => 'grace-media'])->and($s['keys']['secret'])->toBe(['set' => true, 'value' => null]);
    expect(json_encode($s))->not->toContain(CLOUD_KEYS['secret']);
    expect((string) DB::table('media_settings')->value('cloud_credentials'))->not->toContain(CLOUD_KEYS['secret']); // encrypted
    expect(DB::table('audit_events')->where('action', 'media.file_storage_changed')->pluck('changes')->implode(' '))->not->toContain(CLOUD_KEYS['secret'])
        ->not->toContain('grace-media');

    // An empty secret keeps the saved one; the address may be emptied (Amazon S3).
    $this->actingAs($owner)->putJson('/api/media/file-storage', ['file_storage' => 'cloud', 'keys' => ['endpoint' => '', 'region' => 'eu-west-1', 'secret' => '']])->assertOk();
    $c = MediaSetting::query()->first()->cloud_credentials;
    expect($c)->secret->toBe(CLOUD_KEYS['secret'])->region->toBe('eu-west-1')->not->toHaveKey('endpoint');
});

it('signs links with the real S3 driver: path style for other services, virtual hosts for Amazon S3', function () {
    [, $owner] = churchWithAssemblies(['features' => ['media']]);
    $this->actingAs($owner)->putJson('/api/media/file-storage', ['file_storage' => 'cloud', 'keys' => CLOUD_KEYS])->assertOk();
    $files = app(MediaFiles::class);
    $link = $files->cloud(MediaSetting::query()->first())->temporaryUrl('episodes/e.mp3', now()->addHour(), ['ResponseContentType' => 'audio/mpeg']);
    expect($link)->toStartWith('https://acc123.r2.cloudflarestorage.com/grace-media/episodes/e.mp3?')->toContain('X-Amz-Signature=')
        ->toContain('X-Amz-Credential=AKIDEXAMPLE')->toContain('response-content-type=audio%2Fmpeg')->not->toContain(CLOUD_KEYS['secret']);

    $this->actingAs($owner)->putJson('/api/media/file-storage', ['file_storage' => 'cloud', 'keys' => ['endpoint' => '', 'region' => 'eu-west-1']])->assertOk();
    expect($files->cloud(MediaSetting::query()->first())->temporaryUrl('episodes/e.mp3', now()->addHour()))
        ->toStartWith('https://grace-media.s3.eu-west-1.amazonaws.com/episodes/e.mp3?');
});

it('checks the cloud storage by writing, reading, opening through a link and removing a test file', function () {
    [, $owner, , $cloud] = cloudChurch($this);
    $opened = 'works';
    Http::fake(['cloud.test/*' => function ($r) use (&$opened, $cloud) {
        $path = ltrim((string) parse_url($r->url(), PHP_URL_PATH), '/');

        return $opened === 'works' ? Http::response($cloud->get($path)) : Http::response('<Error>AccessDenied</Error>', 403);
    }]);
    $this->actingAs($owner)->postJson('/api/media/file-storage/check')->assertOk()->assertJsonPath('message', fn ($m) => str_contains($m, 'works'));
    expect($cloud->allFiles())->toBe([]);
    $opened = 'refused';
    $this->actingAs($owner)->postJson('/api/media/file-storage/check')->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'answer 403'));
});

it('keeps new podcast audio in the cloud and sends listeners to a signed link; removing an episode removes it there', function () {
    [, $owner, , $cloud] = cloudChurch($this);
    openPodcast($this, $owner);
    $id = addEpisode($this, $owner);
    $e = PodcastEpisode::query()->find($id);
    expect($e->audio_in_cloud)->toBeTrue();
    $cloud->assertExists($e->audio_path);
    Storage::disk('podcast')->assertMissing($e->audio_path);

    $r = $this->get("/podcast/audio/{$id}.mp3")->assertRedirect();
    expect($r->headers->get('Location'))->toStartWith('https://cloud.test/'.$e->audio_path)
        ->and($r->headers->get('Cache-Control'))->toContain('private')->toContain('max-age=300');
    $this->get('/podcast/feed.xml')->assertOk()->assertSee(url("/podcast/audio/{$id}.mp3"), false); // the feed's address never changes

    $this->actingAs($owner)->deleteJson("/api/podcast/episodes/{$id}", ['reason' => 'Uploaded twice'])->assertOk();
    $cloud->assertMissing($e->audio_path);
});

it('puts a fetched recording in the cloud, and keeps it on this server with a note when the cloud refuses', function () {
    [, $owner, $lamashegu, $cloud] = cloudChurch($this);
    $this->actingAs($owner)->putJson('/api/media/stream-settings', ['stream_provider' => 'own', 'keys' => ['hls_url' => 'https://live.grace.test',
        'rtmp_url' => 'rtmp://live.grace.test']])->assertOk();
    $this->actingAs($owner)->putJson('/api/media/settings', ['public_pages' => true])->assertOk();
    $cloud = Storage::fake(MediaFiles::DISK);
    $cloud->buildTemporaryUrlsUsing(fn (string $path) => 'https://cloud.test/'.$path);
    Storage::fake('media');
    Http::fake(['127.0.0.1:9996/list*' => fn () => Http::response([['start' => '2026-12-13T09:00:00Z', 'duration' => 60.0, 'url' => 'x']]),
        '127.0.0.1:9996/get*' => fn () => Http::response(str_repeat('v', 4000))]);
    $keep = function () use ($owner, $lamashegu) {
        $id = $this->actingAs($owner)->postJson('/api/live', ['unit_id' => $lamashegu->id, 'title' => 'Sunday', 'starts_at' => now()->toIso8601String(), 'make' => true])->json('id');
        $this->actingAs($owner)->postJson("/api/live/{$id}/live")->assertOk();
        $this->actingAs($owner)->postJson("/api/live/{$id}/ended")->assertOk();

        return Sermon::query()->find($this->actingAs($owner)->postJson("/api/live/{$id}/keep", ['speaker' => 'Rev. Mensah', 'is_published' => true])->assertCreated()->json('id'));
    };

    $s = $keep();
    expect($s)->recording_in_cloud->toBeTrue()->recording_note->toBeNull()->recording_bytes->toBe(4000);
    $cloud->assertExists($s->recording_path);
    Storage::disk('media')->assertMissing($s->recording_path);
    $this->get("/sermons/{$s->id}/video.mp4")->assertRedirect('https://cloud.test/'.$s->recording_path);
    $this->actingAs($owner)->get("/api/sermons/{$s->id}/video.mp4")->assertRedirect('https://cloud.test/'.$s->recording_path);

    // The cloud refuses: the recording stays here, still plays, and says why.
    $broken = Mockery::mock(FilesystemAdapter::class);
    $broken->shouldReceive('writeStream')->andThrow(UnableToWriteFile::atLocation('recordings/x.mp4', 'connection refused'));
    Storage::set(MediaFiles::DISK, $broken);
    $t = $keep();
    expect($t)->recording_in_cloud->toBeFalse()->recording_note->toStartWith('Kept on this server: Could not reach the cloud storage');
    Storage::disk('media')->assertExists($t->recording_path);
    $this->get("/sermons/{$t->id}/video.mp4", ['Range' => 'bytes=0-9'])->assertStatus(206);
    expect(LiveStream::query()->count())->toBe(2);
});

it('moves every file to where new files go, and back again', function () {
    [, $owner, , $cloud] = cloudChurch($this, 'server');
    openPodcast($this, $owner);
    $a = addEpisode($this, $owner, 'One');
    $b = addEpisode($this, $owner, 'Two');
    expect(PodcastEpisode::query()->where('audio_in_cloud', true)->count())->toBe(0);
    $this->actingAs($owner)->getJson('/api/media/options')->assertJsonPath('storage.files.server.files', 2)->assertJsonPath('storage.files.cloud.files', 0);

    $this->actingAs($owner)->putJson('/api/media/file-storage', ['file_storage' => 'cloud', 'keys' => []])->assertOk();
    $cloud = Storage::fake(MediaFiles::DISK);
    $cloud->buildTemporaryUrlsUsing(fn (string $path) => 'https://cloud.test/'.$path);
    $this->actingAs($owner)->postJson('/api/media/file-storage/move')->assertOk(); // runs after the answer: in tests, at the end of the request
    $paths = PodcastEpisode::query()->pluck('audio_path');
    expect(PodcastEpisode::query()->where('audio_in_cloud', true)->count())->toBe(2);
    $paths->each(fn ($p) => $cloud->assertExists($p));
    $paths->each(fn ($p) => Storage::disk('podcast')->assertMissing($p));
    $this->actingAs($owner)->getJson('/api/media/options')->assertJsonPath('storage.note', 'Moved 2 files to the cloud storage.')
        ->assertJsonPath('storage.files.cloud.files', 2)->assertJsonPath('storage.files.cloud.bytes', 40000);
    expect(DB::table('audit_events')->where('action', 'podcast_episode.file_moved')->count())->toBe(2);
    $this->get("/podcast/audio/{$a}.mp3")->assertRedirect();

    $this->actingAs($owner)->putJson('/api/media/file-storage', ['file_storage' => 'server', 'keys' => []])->assertOk();
    Storage::set(MediaFiles::DISK, $cloud);
    $this->actingAs($owner)->postJson('/api/media/file-storage/move')->assertOk();
    expect(PodcastEpisode::query()->where('audio_in_cloud', false)->count())->toBe(2);
    $paths->each(fn ($p) => Storage::disk('podcast')->assertExists($p));
    expect($cloud->allFiles())->toBe([]);
    $this->get("/podcast/audio/{$b}.mp3", ['Range' => 'bytes=0-9'])->assertStatus(206);
});
