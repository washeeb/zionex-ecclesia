<?php

use App\Domain\Media\Player;
use App\Models\LiveStream;
use App\Models\Role;
use App\Models\Sermon;
use App\Security\RoleCatalog;
use ZionEX\Platform\Audit\Actor;

// Part 10a: sermons and the live stream (paid extra `media`).

it('reads the video id out of what is pasted, and builds the player from the id alone', function () {
    expect(Player::parse('youtube', 'https://www.youtube.com/watch?v=abcDEF12345&t=30')['ref'])->toBe('abcDEF12345');
    expect(Player::parse('youtube', 'https://youtu.be/abcDEF12345')['ref'])->toBe('abcDEF12345');
    expect(Player::parse('youtube', 'https://www.youtube.com/live/abcDEF12345?si=x')['ref'])->toBe('abcDEF12345');
    expect(Player::parse('youtube', 'abcDEF12345')['ref'])->toBe('abcDEF12345');
    expect(fn () => Player::parse('youtube', 'https://evil.test/"><script>'))->toThrow(DomainException::class);
    $cf = Player::parse('cloudflare', 'https://customer-ab12cd34.cloudflarestream.com/0123456789abcdef0123456789abcdef/iframe');
    expect($cf)->toBe(['ref' => '0123456789abcdef0123456789abcdef', 'cloudflare_code' => 'customer-ab12cd34']);
    expect(Player::parse('mux', 'https://stream.mux.com/AbCdEf0123456789.m3u8')['ref'])->toBe('AbCdEf0123456789');
    expect(Player::embed('youtube', 'abcDEF12345', null))->toStartWith('https://www.youtube-nocookie.com/embed/abcDEF12345');
    expect(Player::embed('cloudflare', '0123456789abcdef0123456789abcdef', null))->toBeNull();
});

it('stays shut unless the licence names media', function () {
    [, $owner, , $lamashegu] = churchWithAssemblies(['features' => ['inventory']]);
    $this->actingAs($owner)->getJson('/api/media/options')->assertForbidden();
    $this->actingAs($owner)->postJson('/api/sermons', ['unit_id' => $lamashegu->id, 'title' => 'Grace', 'speaker' => 'Pastor A'])->assertStatus(422);
    $this->get('/watch')->assertNotFound();
});

it('keeps sermons in series, runs live services, and shows only what is published on the public pages', function () {
    [, $owner, , $lamashegu, $bolga] = churchWithAssemblies(['features' => ['media']]);
    $media = staffWith($owner, 'media_team', $lamashegu, 'media@zoe.test');
    $secretary = staffWith($owner, 'secretary', $lamashegu, 'sec@zoe.test');

    $series = $this->actingAs($owner)->postJson('/api/sermon-series', ['name' => 'Romans'])->assertCreated()->json('id');
    $this->actingAs($media)->postJson('/api/sermon-series', ['name' => 'romans'])->assertStatus(422);

    $sermon = fn (array $d) => $this->actingAs($media)->postJson('/api/sermons', $d + ['unit_id' => $lamashegu->id, 'speaker' => 'Rev. Mensah']);
    $one = $sermon(['title' => 'Justified by faith', 'series_id' => $series, 'scripture' => 'Romans 5:1-11', 'video_provider' => 'youtube',
        'video' => 'https://youtu.be/abcDEF12345', 'notes' => "Peace with God\n<b>not bold</b>", 'is_published' => true, 'preached_on' => today()->subDays(7)->toDateString()])
        ->assertCreated()->json('id');
    $sermon(['title' => 'Draft', 'is_published' => false])->assertCreated();
    $sermon(['title' => 'Tomorrow', 'preached_on' => today()->addDay()->toDateString()])->assertStatus(422);
    $sermon(['title' => 'Bad link', 'video_provider' => 'youtube', 'video' => 'not a link'])->assertStatus(422);
    // The media team at Lamashegu cannot add Bolga's sermons; the secretary runs none.
    $this->actingAs($media)->postJson('/api/sermons', ['unit_id' => $bolga->id, 'title' => 'Elsewhere', 'speaker' => 'X'])->assertStatus(422);
    $this->actingAs($secretary)->getJson('/api/media/options')->assertForbidden();

    $this->actingAs($media)->getJson('/api/sermons?q=romans')->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.series.name', 'Romans');
    $this->actingAs($media)->getJson("/api/sermons/{$one}")->assertJsonPath('video', 'https://www.youtube.com/watch?v=abcDEF12345')
        ->assertJsonPath('public_url', url('/sermons/'.$one));

    // A live service: scheduled, live, ended, kept as a sermon.
    $live = $this->actingAs($media)->postJson('/api/live', ['unit_id' => $lamashegu->id, 'title' => 'Sunday service', 'starts_at' => now()->addHour()->toIso8601String(),
        'provider' => 'youtube', 'source' => 'https://www.youtube.com/live/zyxWVU98765'])->assertCreated()->json('id');
    $this->actingAs($media)->postJson("/api/live/{$live}/ended")->assertStatus(422);
    $this->actingAs($media)->postJson("/api/live/{$live}/keep", [])->assertStatus(422);

    // Public pages are shut until the church opens them; opening them is church-wide.
    $this->get('/watch')->assertNotFound();
    $this->actingAs($media)->putJson('/api/media/settings', ['public_pages' => true])->assertStatus(422);
    $this->actingAs($owner)->putJson('/api/media/settings', ['public_pages' => true, 'intro' => 'Join us every Sunday'])->assertOk();
    auth()->logout();
    $this->get('/watch')->assertOk()->assertSee('Nothing is live right now.')->assertSee('Sunday service')->assertDontSee('youtube-nocookie.com/embed/zyx', false);

    $this->actingAs($media)->postJson("/api/live/{$live}/live")->assertOk();
    $this->actingAs($media)->postJson("/api/live/{$live}/live")->assertStatus(422);
    auth()->logout();
    $this->get('/watch')->assertOk()->assertSee('Live now')->assertSee('https://www.youtube-nocookie.com/embed/zyxWVU98765', false);
    $this->actingAs($media)->postJson("/api/live/{$live}/ended")->assertOk();
    $kept = $this->actingAs($media)->postJson("/api/live/{$live}/keep", ['speaker' => 'Rev. Mensah', 'series_id' => $series, 'is_published' => true])
        ->assertCreated()->json('id');
    $this->actingAs($media)->postJson("/api/live/{$live}/keep", ['speaker' => 'Rev. Mensah'])->assertStatus(422);
    expect(Sermon::query()->find($kept))->video_ref->toBe('zyxWVU98765')->title->toBe('Sunday service');
    expect(LiveStream::query()->find($live)->sermon_id)->toBe($kept);
    $this->actingAs($media)->patchJson("/api/live/{$live}", ['unit_id' => $lamashegu->id, 'title' => 'Changed', 'starts_at' => now()->toIso8601String(),
        'provider' => 'youtube', 'source' => 'abcDEF12345'])->assertStatus(422);

    // The public sermon list: published only, notes escaped, the draft nowhere.
    auth()->logout();
    $this->get('/sermons')->assertOk()->assertSee('Justified by faith')->assertSee('Join us every Sunday')->assertDontSee('Draft');
    $this->get('/sermons?series='.$series)->assertSee('Sunday service');
    $this->get('/sermons/'.$one)->assertOk()->assertSee('Romans 5:1-11')->assertSee('&lt;b&gt;not bold&lt;/b&gt;', false)
        ->assertSee('https://www.youtube-nocookie.com/embed/abcDEF12345', false);
    $draft = Sermon::query()->where('title', 'Draft')->sole();
    $this->get('/sermons/'.$draft->id)->assertNotFound();

    // A live service that never started shows on the to-do list.
    LiveStream::query()->create(['church_id' => $owner->church_id, 'unit_id' => $lamashegu->id, 'title' => 'Forgotten', 'starts_at' => now()->subHours(3),
        'provider' => 'youtube', 'source_ref' => 'abcDEF12345', 'created_by' => $owner->id]);
    $this->actingAs($media)->getJson('/api/portal')->assertJsonFragment(['label' => 'Live services past their start, never started', 'count' => 1]);
});

it('gives the built-in roles of an older church the permissions later parts added', function () {
    [$church, $owner] = churchWithAssemblies(['features' => ['media']]);
    $pastor = Role::query()->where('church_id', $church->id)->where('key', 'pastor')->sole();
    $pastor->update(['permissions' => array_values(array_diff($pastor->permissions, ['media.manage', 'inventory.view']))]);
    $custom = Role::query()->where('church_id', $church->id)->where('key', 'pastor')->sole()->replicate()->fill(['key' => 'mine', 'name' => 'Mine', 'is_system' => false]);
    $custom->save();
    expect(RoleCatalog::grantNew(Actor::system($church->id, 'Update', 'cli'), $church, ['media.manage', 'inventory.view']))->toBe(1);
    expect($pastor->fresh()->permissions)->toContain('media.manage', 'inventory.view');
    expect($custom->fresh()->permissions)->not->toContain('media.manage');
});
