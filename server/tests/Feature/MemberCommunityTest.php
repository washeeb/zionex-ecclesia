<?php

use App\Domain\Care\Prayers;
use App\Domain\Church\Departments;
use App\Domain\Groups\Groups;
use App\Domain\MemberApp\MemberSignIn;
use App\Models\LiveStream;
use App\Models\PrayerRequest;
use App\Models\Sermon;
use Illuminate\Support\Str;

// Part 11c: prayer requests, the member's own groups, sermons and the live service in the member app.

it('sends a prayer request to the pastors, who are told; the member sees only what they sent, and says when it is answered', function () {
    [$owner, $lamashegu, $add] = memberAppChurch();
    $pastor = staffWith($owner, 'pastor', $lamashegu, 'pastor@zoe.test');
    $kofi = $add('Kofi', '0243334444');
    $ama = $add('Ama', '0241112222');
    // Taken down by the pastor about Kofi: not his to see in the app.
    app(Prayers::class)->record($pastor, $lamashegu, $kofi, null, false, 'Pray for Kofi\'s job', 'pastors', null);

    $this->actingAs(app(MemberSignIn::class)->accountFor($kofi), 'member');
    $this->postJson('/my-api/prayers', ['request' => '  ', 'sharing' => 'pastors'])->assertStatus(422);
    $this->postJson('/my-api/prayers', ['request' => 'Healing', 'sharing' => 'chain'])->assertStatus(422);
    $id = $this->postJson('/my-api/prayers', ['request' => 'Healing for my mother', 'sharing' => 'pastors', 'anonymous' => true])->assertCreated()
        ->assertJsonPath('anonymous', false) // the pastors always see who asked
        ->json('id');
    $this->postJson('/my-api/prayers', ['request' => 'Thanks for a new baby', 'sharing' => 'church', 'anonymous' => true])->assertCreated()->assertJsonPath('anonymous', true);
    expect(array_column($this->getJson('/my-api/prayers')->assertOk()->json('requests'), 'request'))->toBe(['Thanks for a new baby', 'Healing for my mother']);
    expect(PrayerRequest::query()->find($id))->unit_id->toBe($lamashegu->id)->received_by->toBeNull()->from_app->toBeTrue();

    // The pastor hears of it on the bell and reads it in the office, marked as from the app.
    nextRequest();
    expect($pastor->notifications()->count())->toBe(2)->and($pastor->notifications()->first()->data['body'])->toBe('Sent from the member app.');
    $row = collect($this->actingAs($pastor)->getJson('/api/prayer-requests')->assertOk()->json('rows'))->firstWhere('id', $id);
    expect($row['received_by'])->toBe('The member, in the app')->and($row['request'])->toBe('Healing for my mother');

    // Another member cannot touch it; Kofi says it was answered, and then it is no longer open.
    nextRequest();
    $this->actingAs(app(MemberSignIn::class)->accountFor($ama), 'member');
    $this->postJson("/my-api/prayers/{$id}/withdraw")->assertNotFound();
    expect($this->getJson('/my-api/prayers')->json('requests'))->toBe([]);
    $this->actingAs(app(MemberSignIn::class)->accountFor($kofi), 'member');
    $this->postJson("/my-api/prayers/{$id}/answered", ['testimony' => 'She is home'])->assertOk()->assertJsonPath('status', 'answered')->assertJsonPath('testimony', 'She is home');
    $this->postJson("/my-api/prayers/{$id}/withdraw")->assertStatus(422);
});

it('shows the groups and departments the member is in, with who leads them', function () {
    [$owner, $lamashegu, $add] = memberAppChurch();
    $kofi = $add('Kofi', '0243334444');
    $ama = $add('Ama', '0241112222');
    $cell = app(Departments::class)->addGroup($owner, $lamashegu, 'Lamashegu home cell', null, 'cell');
    $choir = app(Departments::class)->addGroup($owner, $lamashegu, 'Choir', null, 'choir');
    $groups = app(Groups::class);
    $groups->join($owner, $cell, $kofi);
    $groups->join($owner, $cell, $ama, 'leader');
    $groups->leave($owner, $groups->join($owner, $choir, $kofi));
    $groups->meeting($owner, $cell, today()->toDateString(), 'Prayer', 0, [$kofi->id]);

    $this->actingAs(app(MemberSignIn::class)->accountFor($kofi), 'member');
    $r = $this->getJson('/my-api/groups')->assertOk()->json();
    expect($r['groups'])->toHaveCount(1)
        ->and($r['groups'][0])->toMatchArray(['name' => 'Lamashegu home cell', 'kind' => 'cell', 'role' => 'member', 'place' => 'Lamashegu Assembly',
            'last_met' => today()->toDateString(), 'leaders' => [['name' => 'Ama Mensah', 'role' => 'leader']]])
        ->and(json_encode($r))->not->toContain('0241112222');
});

it('shows published sermons and the live service to members, even with the public pages shut, and only with the media extra', function () {
    [$owner, $lamashegu, $add] = memberAppChurch(['member_app', 'media']);
    $kofi = $add('Kofi', '0243334444');
    $one = $this->actingAs($owner)->postJson('/api/sermons', ['unit_id' => $lamashegu->id, 'speaker' => 'Rev. Mensah', 'title' => 'Justified by faith',
        'scripture' => 'Romans 5:1-11', 'video_provider' => 'youtube', 'video' => 'https://youtu.be/abcDEF12345', 'is_published' => true,
        'preached_on' => today()->subDays(7)->toDateString()])->assertCreated()->json('id');
    $this->actingAs($owner)->postJson('/api/sermons', ['unit_id' => $lamashegu->id, 'speaker' => 'Rev. Mensah', 'title' => 'Draft', 'is_published' => false])->assertCreated();
    $draft = Sermon::query()->where('title', 'Draft')->value('id');
    $live = $this->actingAs($owner)->postJson('/api/live', ['unit_id' => $lamashegu->id, 'title' => 'Sunday service', 'starts_at' => now()->addHour()->toIso8601String(),
        'provider' => 'youtube', 'source' => 'https://www.youtube.com/live/zyxWVU98765'])->assertCreated()->json('id');

    nextRequest();
    $this->get('/watch')->assertNotFound(); // the public pages stay shut
    $this->actingAs(app(MemberSignIn::class)->accountFor($kofi), 'member');
    $r = $this->getJson('/my-api/live')->assertOk()->json();
    expect($r['open'])->toBeTrue()->and($r['live'])->toBe([])->and($r['next'][0])->toMatchArray(['title' => 'Sunday service', 'player' => null]);
    LiveStream::query()->whereKey($live)->update(['status' => 'live', 'went_live_at' => now()]);
    expect($this->getJson('/my-api/live')->json('live.0.player'))->toBe('https://www.youtube-nocookie.com/embed/zyxWVU98765?rel=0&modestbranding=1&playsinline=1');

    expect(array_column($this->getJson('/my-api/sermons?q=romans')->assertOk()->json('rows'), 'title'))->toBe(['Justified by faith']);
    $this->getJson("/my-api/sermons/{$one}")->assertOk()->assertJsonPath('scripture', 'Romans 5:1-11')
        ->assertJsonPath('player', 'https://www.youtube-nocookie.com/embed/abcDEF12345?rel=0&modestbranding=1&playsinline=1');
    $this->getJson("/my-api/sermons/{$draft}")->assertNotFound();
});

it('says sermons and the live service are not here without the media extra', function () {
    [, , $add] = memberAppChurch();
    $this->actingAs(app(MemberSignIn::class)->accountFor($add('Kofi', '0243334444')), 'member');
    $this->getJson('/my-api/live')->assertOk()->assertJsonPath('open', false);
    $this->getJson('/my-api/sermons')->assertOk()->assertJsonPath('open', false);
    $this->getJson('/my-api/sermons/'.Str::uuid7())->assertNotFound();
});
