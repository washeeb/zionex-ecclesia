<?php

use App\Domain\Events\Events;
use App\Domain\Members\Members;
use App\Domain\Messages\Announcements;
use App\Domain\Messages\Messaging;
use App\Domain\Messages\MessagingException;
use App\Domain\Messages\Reminders;
use App\Domain\Planning\Rotas;
use App\Models\Message;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

// Part 6b: notices at a place and the places under it; automatic reminders; choosing by age and by absence.

it('shows a district notice at its assemblies, keeps drafts to those who write them, and prints the week\'s notices', function () {
    [$church, $owner, $district, $lamashegu, $bolga] = churchWithAssemblies();
    $pastor = staffWith($owner, 'pastor', $lamashegu, 'pastor@example.test');
    $notices = app(Announcements::class);

    $convention = $notices->save($owner, null, $district, ['title' => 'District convention', 'body' => 'All assemblies meet at Tamale on Saturday.',
        'starts_on' => today()->toDateString(), 'ends_on' => today()->addWeek()->toDateString(), 'pinned' => true]);
    expect($notices->visible($pastor)->pluck('id')->all())->toBe([]); // a draft
    $notices->publish($owner, $convention);
    $local = $notices->save($pastor, null, $lamashegu, ['title' => 'Harvest', 'body' => 'Bring your harvest on Sunday.', 'starts_on' => today()->toDateString()]);
    $notices->publish($pastor, $local);

    expect($notices->visible($pastor)->count())->toBe(2)
        ->and(fn () => $notices->withdraw($pastor, $convention->fresh(), 'Not ours'))->toThrow(MessagingException::class, 'may not change')
        ->and(fn () => $notices->save($pastor, null, $bolga, ['title' => 'x', 'body' => 'y']))->toThrow(MessagingException::class, 'may not put');
    $this->actingAs($pastor)->getJson("/api/announcements/sheet?unit_id={$lamashegu->id}")->assertOk()
        ->assertJsonPath('rows.0.title', 'District convention')->assertJsonPath('rows.1.title', 'Harvest');
    $this->actingAs($pastor)->getJson("/api/announcements/sheet?unit_id={$bolga->id}")->assertOk()->assertJsonCount(0, 'rows');

    // Through the screens' own calls too: a draft put up, then taken down.
    $draft = $notices->save($pastor, null, $lamashegu, ['title' => 'Choir rehearsal', 'body' => 'Friday at 6.', 'starts_on' => today()->toDateString()]);
    $this->actingAs($pastor)->postJson("/api/announcements/{$draft->id}/publish")->assertOk()->assertJsonPath('status', 'published');
    $this->actingAs($pastor)->postJson("/api/announcements/{$draft->id}/withdraw", ['reason' => 'Rehearsal moved'])->assertOk()->assertJsonPath('status', 'withdrawn');
    $this->actingAs($pastor)->postJson("/api/announcements/{$convention->id}/withdraw", ['reason' => 'Not ours'])->assertStatus(422);

    $notices->withdraw($owner, $convention->fresh(), 'Moved to next month');
    $this->actingAs($pastor)->getJson('/api/announcements?when=now')->assertOk()->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.title', 'Harvest');
});

it('writes rota, event and birthday reminders once a day at the set time, and they go like any message', function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-10 06:30:00', 'UTC'));
    [$church, $owner, $district, $lamashegu] = churchWithAssemblies();
    app(Messaging::class)->saveSettings($owner, ['sms_provider' => 'arkesel', 'sms_sender' => 'Grace', 'keys' => ['api_key' => 'k-1'], 'country_code' => '233',
        'audience_rule' => 'not_refused']);
    $m = app(Members::class);
    $ama = $m->add($owner, $lamashegu, ['first_name' => 'Ama', 'last_name' => 'Mensah', 'phone' => '0241111111'], stage('member'));
    $kofi = $m->add($owner, $lamashegu, ['first_name' => 'Kofi', 'last_name' => 'Mensah', 'phone' => '0242222222'], stage('member'));
    $esi = $m->add($owner, $lamashegu, ['first_name' => 'Esi', 'last_name' => 'Mensah', 'phone' => '0243333333', 'date_of_birth' => '1990-03-10'], stage('member'));
    $ushers = app(Rotas::class)->add($owner, $lamashegu, null, 'Ushers', null, 2);
    app(Rotas::class)->assign($owner, $ushers, $ama, '2027-03-11', null);
    $events = app(Events::class);
    $camp = $events->plan($owner, $lamashegu, ['title' => 'Youth camp', 'starts_at' => '2027-03-12T10:00:00Z', 'registration' => true]);
    $events->publish($owner, $camp->fresh());
    $events->register($owner, $camp->tickets()->firstOrFail(), $kofi, null, null, null, 1);

    $reminders = app(Reminders::class);
    expect(fn () => $reminders->save($owner, 'rota', ['is_on' => true, 'send_time' => '7am']))->toThrow(MessagingException::class, '07:00');
    foreach (['rota' => 1, 'event' => 2, 'birthday' => 0] as $kind => $days) {
        $reminders->save($owner, $kind, ['is_on' => true, 'channel' => 'sms', 'days_before' => $days, 'send_time' => '07:00']);
    }
    expect($reminders->run())->toBe(0); // not seven yet
    $this->travelTo(CarbonImmutable::parse('2027-03-10 07:05:00', 'UTC'));
    expect($reminders->run())->toBe(3)->and($reminders->run())->toBe(0);

    Http::fake(['sms.arkesel.com/*' => fn (HttpRequest $r) => Http::response(['status' => 'success',
        'data' => array_map(fn ($n) => ['recipient' => $n, 'id' => "id-{$n}"], $r['recipients'])])]);
    expect(app(Messaging::class)->sendDue())->toBe(3);
    $texts = collect(Http::recorded())->map(fn ($x) => $x[0]['message'])->sort()->values()->all();
    expect($texts)->toBe([
        'Happy birthday, Esi! '.$church->name.' celebrates you today. God bless you.',
        'Hello Ama, a reminder: you are on the Ushers rota at Lamashegu Assembly on Thursday 11 March. Thank you for serving!',
        'Hello Kofi, a reminder: Youth camp is on Friday 12 March, 10:00. We look forward to seeing you.',
    ])->and(Message::query()->where('made_by', 'birthday')->value('created_by'))->toBeNull();
    $this->actingAs($owner)->getJson('/api/messages')->assertOk()->assertJsonFragment(['by' => 'Automatic reminder']);
});

it('chooses members by age and by not being seen at services', function () {
    [$church, $owner, $district, $lamashegu] = churchWithAssemblies();
    $m = app(Members::class);
    $add = fn ($first, $dob) => $m->add($owner, $lamashegu, ['first_name' => $first, 'last_name' => 'Mensah', 'email' => strtolower($first).'@example.test',
        'date_of_birth' => $dob], stage('member'));
    $add('Teen', today()->subYears(15)->toDateString());
    $add('Young', today()->subYears(25)->toDateString());
    $add('Elder', today()->subYears(70)->toDateString());
    $add('Unknown', null);
    $messaging = app(Messaging::class);
    $names = fn (array $a) => $messaging->preview($owner, $lamashegu, 'email', $a, 'x')['sample'];

    expect($names(['age_min' => 13, 'age_max' => 35]))->toEqualCanonicalizing(['Teen Mensah', 'Young Mensah'])
        ->and($names(['age_min' => 60]))->toBe(['Elder Mensah'])
        ->and($names(['absent_weeks' => 4]))->toHaveCount(4)
        ->and($messaging->describe($owner, $lamashegu, ['age_min' => 13, 'age_max' => 35, 'absent_weeks' => 4]))
        ->toBe('Everyone at Lamashegu Assembly · aged 13 to 35 · not seen for 4 weeks');
});

it('sends birthday greetings by e-mail under a plain subject', function () {
    $this->travelTo(CarbonImmutable::parse('2027-05-02 08:00:00', 'UTC'));
    [$church, $owner, $district, $lamashegu] = churchWithAssemblies();
    app(Members::class)->add($owner, $lamashegu, ['first_name' => 'Yaa', 'last_name' => 'Boateng', 'email' => 'yaa@example.test', 'date_of_birth' => '2000-05-02'], stage('member'));
    app(Reminders::class)->save($owner, 'birthday', ['is_on' => true, 'channel' => 'email', 'send_time' => '07:00']);

    expect(app(Reminders::class)->run())->toBe(1)
        ->and(Message::query()->where('made_by', 'birthday')->value('subject'))->toBe('Happy birthday');
});
