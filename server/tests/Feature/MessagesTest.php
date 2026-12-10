<?php

use App\Domain\Church\Departments;
use App\Domain\Groups\Groups;
use App\Domain\Members\Members;
use App\Domain\Messages\Messaging;
use App\Domain\Messages\MessagingException;
use App\Domain\Messages\Phone;
use App\Domain\Messages\SmsText;
use App\Models\Message;
use App\Models\MessageOptOut;
use App\Models\MessageRecipient;
use App\Security\Scope;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;

// Part 6a: SMS through Hubtel, Arkesel, mNotify or Twilio, and e-mail; who gets a message; delivery; the stop list.

function smsSettings($owner, string $provider = 'arkesel'): void
{
    $keys = ['hubtel' => ['client_id' => 'hub-id', 'client_secret' => 'hub-secret-9876'], 'arkesel' => ['api_key' => 'ark-key-1234'],
        'mnotify' => ['api_key' => 'mno-key-5555'], 'twilio' => ['account_sid' => 'AC123', 'auth_token' => 'tw-token-4321']][$provider];
    app(Messaging::class)->saveSettings($owner, ['sms_provider' => $provider, 'sms_sender' => 'Grace', 'keys' => $keys, 'country_code' => '233',
        'audience_rule' => 'not_refused']);
}

it('writes numbers the international way and counts SMS parts', function () {
    expect(Phone::normalise('024 123 4567', '233'))->toBe('233241234567')
        ->and(Phone::normalise('+233 24 123 4567', '233'))->toBe('233241234567')
        ->and(Phone::normalise('00233241234567', '233'))->toBe('233241234567')
        ->and(Phone::normalise('241234567', '233'))->toBe('233241234567')
        ->and(Phone::normalise('12345', '233'))->toBeNull()
        ->and(SmsText::measure(str_repeat('a', 160))['parts'])->toBe(1)
        ->and(SmsText::measure(str_repeat('a', 161))['parts'])->toBe(2)
        ->and(SmsText::measure('Akwaaba ɛ')['plain'])->toBeFalse()
        ->and(SmsText::measure(str_repeat('ɔ', 71))['parts'])->toBe(2);
});

it('keeps the provider keys secret and sends through each provider the way it expects', function (string $provider, string $url, array $answer, int $status, Closure $sent) {
    [$church, $owner] = withOwner();
    Http::fake([$url => Http::response($answer, $status)]);
    smsSettings($owner, $provider);
    $this->actingAs($owner)->getJson('/api/message-settings')->assertOk()->assertJsonPath('sms_provider', $provider)->assertJsonPath('ready', true)
        ->assertJsonMissing(['tw-token-4321'])->assertJsonMissing(['ark-key-1234'])->assertJsonMissing(['hub-secret-9876'])->assertJsonMissing(['mno-key-5555']);
    expect(DB::table('audit_events')->where('action', 'message_settings.changed')->pluck('changes')->implode(' '))
        ->not->toContain('secret')->not->toContain('key-')->not->toContain('token');
    // Saving again without the keys keeps them.
    app(Messaging::class)->saveSettings($owner, ['sms_provider' => $provider, 'sms_sender' => 'Grace', 'keys' => [], 'country_code' => '233', 'audience_rule' => 'not_refused']);

    expect(app(Messaging::class)->testSms($owner, '024 123 4567'))->toContain('took the message');
    Http::assertSent(fn (HttpRequest $r) => $sent($r));
})->with([
    'Hubtel' => ['hubtel', 'sms.hubtel.com/*', ['batchId' => 'b1', 'status' => 0, 'data' => [['recipient' => '233241234567', 'messageId' => 'h-1']]], 200,
        fn (HttpRequest $r) => $r->url() === 'https://sms.hubtel.com/v1/messages/batch/simple/send' && $r['From'] === 'Grace' && $r['Recipients'] === ['233241234567']
            && $r->hasHeader('Authorization', 'Basic '.base64_encode('hub-id:hub-secret-9876'))],
    'Arkesel' => ['arkesel', 'sms.arkesel.com/*', ['status' => 'success', 'data' => [['recipient' => '233241234567', 'id' => 'a-1']]], 200,
        fn (HttpRequest $r) => $r->url() === 'https://sms.arkesel.com/api/v2/sms/send' && $r->hasHeader('api-key', 'ark-key-1234')
            && $r['sender'] === 'Grace' && $r['recipients'] === ['233241234567']],
    'mNotify' => ['mnotify', 'api.mnotify.com/*', ['status' => 'success', 'code' => '2000', 'summary' => ['_id' => 'C-1', 'total_sent' => 1]], 200,
        fn (HttpRequest $r) => str_starts_with($r->url(), 'https://api.mnotify.com/api/sms/quick?key=mno-key-5555') && $r['recipient'] === ['233241234567']
            && $r['sender'] === 'Grace' && $r['is_schedule'] === false],
    'Twilio' => ['twilio', 'api.twilio.com/*', ['sid' => 'SM1', 'status' => 'queued'], 201,
        fn (HttpRequest $r) => $r->url() === 'https://api.twilio.com/2010-04-01/Accounts/AC123/Messages.json' && $r['To'] === '+233241234567'
            && $r['From'] === 'Grace' && $r->hasHeader('Authorization', 'Basic '.base64_encode('AC123:tw-token-4321'))],
]);

it('sends an SMS to the right people, once per number, and collects delivery reports', function () {
    [$church, $owner, $district, $lamashegu, $bolga] = churchWithAssemblies();
    smsSettings($owner);
    $members = app(Members::class);
    $add = fn ($first, $phone, $at = null) => $members->add($owner, $at ?? $lamashegu, ['first_name' => $first, 'last_name' => 'Mensah', 'phone' => $phone], stage('member'));
    $ama = $add('Ama', '024 111 1111');
    $kofi = $add('Kofi', '0242222222');
    $esi = $add('Esi', '024 222 2222'); // shares Kofi's phone
    $yaw = $add('Yaw', null);
    $abena = $add('Abena', '0243333333');
    $kwame = $add('Kwame', '0244444444');
    $far = $add('Far', '0245555555', $bolga);
    $members->recordConsent($owner, $abena, 'messages', false, 'form');
    app(Messaging::class)->stop($owner, 'sms', '+233244444444', 'Asked by phone');

    Http::fake(['sms.arkesel.com/api/v2/sms/send' => fn (HttpRequest $r) => Http::response(['status' => 'success',
        'data' => array_map(fn ($n) => ['recipient' => $n, 'id' => "id-{$n}"], $r['recipients'])]),
        'sms.arkesel.com/api/v2/sms/message-reports' => Http::response(['status' => 'success', 'data' => [
            'id-233241111111' => ['status' => 'DELIVERED'], 'id-233242222222' => ['status' => 'UNDELIVERED']]])]);

    $preview = $this->actingAs($owner)->postJson('/api/messages/preview', ['unit_id' => $lamashegu->id, 'channel' => 'sms',
        'body' => 'Hello {first_name}, service is at 9.'])->assertOk()->json();
    expect($preview['total'])->toBe(6)->and($preview['will_get'])->toBe(2)
        ->and($preview['skipped'])->toEqual(['same_address' => 1, 'no_address' => 1, 'refused' => 1, 'opted_out' => 1]);

    $id = $this->actingAs($owner)->postJson('/api/messages', ['unit_id' => $lamashegu->id, 'channel' => 'sms', 'body' => 'Hello {first_name}, service is at 9.'])
        ->assertCreated()->json('id');
    // Sent straight after the answer.
    $m = Message::query()->findOrFail($id);
    expect($m->status)->toBe('sent')->and($m->recipients()->where('status', 'sent')->count())->toBe(2);
    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/sms/send') && $r['message'] === 'Hello Ama, service is at 9.');
    expect(Http::recorded(fn (HttpRequest $r) => str_ends_with($r->url(), '/sms/send')))->toHaveCount(2); // two wordings: Ama, and Esi or Kofi
    expect($m->recipients()->pluck('member_id'))->not->toContain($far->id);

    $this->travel(2)->minutes();
    expect(app(Messaging::class)->checkDeliveries())->toBe(2)
        ->and($m->recipients()->where('status', 'delivered')->count())->toBe(1)
        ->and($m->recipients()->where('status', 'failed')->value('error'))->toBe('Arkesel: UNDELIVERED');
    $this->actingAs($owner)->getJson("/api/messages/{$id}")->assertOk()->assertJsonPath('figures.delivered', 1)->assertJsonPath('figures.failed', 1)
        ->assertJsonPath('figures.skipped', 4);
    $this->actingAs($owner)->getJson("/api/messages/{$id}/recipients?status=skipped")->assertOk()->assertJsonCount(4, 'rows');
});

it('stops when the provider refuses, and goes on from there when sent again', function () {
    [$church, $owner, $district, $lamashegu] = churchWithAssemblies();
    smsSettings($owner);
    $ama = app(Members::class)->add($owner, $lamashegu, ['first_name' => 'Ama', 'last_name' => 'Mensah', 'phone' => '0241111111'], stage('member'));
    Http::fake(['sms.arkesel.com/*' => Http::sequence()->push(['status' => 'error', 'message' => 'Insufficient balance or invalid coverage!'], 402)
        ->push(['status' => 'success', 'data' => [['recipient' => '233241111111', 'id' => 'x1']]])]);
    $m = app(Messaging::class)->compose($owner, $lamashegu, ['channel' => 'sms', 'body' => 'Hi', 'audience' => ['members' => [$ama->id]]]);
    app(Messaging::class)->sendDue();
    expect($m->fresh()->status)->toBe('failed')->and($m->fresh()->error)->toContain('not enough SMS credit')
        ->and($m->recipients()->where('status', 'queued')->count())->toBe(1);
    app(Messaging::class)->retry($owner, $m->fresh());
    app(Messaging::class)->sendDue();
    expect($m->fresh()->status)->toBe('sent')->and($m->recipients()->value('provider_ref'))->toBe('x1');

    // A message for later waits, and can be cancelled.
    $later = app(Messaging::class)->compose($owner, $lamashegu, ['channel' => 'sms', 'body' => 'Later', 'send_at' => now()->addDay()->toIso8601String()]);
    expect(app(Messaging::class)->sendDue())->toBe(0);
    app(Messaging::class)->cancel($owner, $later, 'Wrong day');
    expect($later->fresh()->status)->toBe('cancelled')
        ->and(fn () => app(Messaging::class)->compose($owner, $lamashegu, ['channel' => 'sms', 'body' => 'Old', 'send_at' => now()->subDay()->toIso8601String()]))
        ->toThrow(MessagingException::class, 'next 90 days');
});

it('lets a group leader message only their group, and e-mails carry a link that stops them', function () {
    [$church, $owner, $district, $lamashegu] = churchWithAssemblies();
    $members = app(Members::class);
    $ama = $members->add($owner, $lamashegu, ['first_name' => 'Ama', 'last_name' => 'Mensah', 'email' => 'Ama@Example.com'], stage('member'));
    $kofi = $members->add($owner, $lamashegu, ['first_name' => 'Kofi', 'last_name' => 'Mensah', 'email' => 'kofi@example.com'], stage('member'));
    $choir = app(Departments::class)->addGroup($owner, $lamashegu, 'Choir');
    app(Groups::class)->join($owner, $choir, $ama);
    $leader = staffWith($owner, 'group_leader', Scope::group($choir), 'leader@example.com');

    $messaging = app(Messaging::class);
    expect($messaging->reachable($leader)->pluck('members.id')->all())->toBe([$ama->id])
        ->and(fn () => $messaging->compose($leader, $lamashegu, ['channel' => 'email', 'subject' => 'Hi', 'body' => 'x', 'audience' => ['members' => [$kofi->id]]]))
        ->toThrow(MessagingException::class, 'Nobody on this list');
    $m = $messaging->compose($leader, $lamashegu, ['channel' => 'email', 'subject' => 'Choir practice', 'body' => 'Dear {first_name}, practice is on Friday.']);
    $messaging->sendDue();
    expect($m->fresh()->status)->toBe('sent')->and($m->recipients()->pluck('address')->all())->toBe(['ama@example.com']);

    $r = $m->recipients()->first();
    $link = URL::signedRoute('messages.stop', ['recipient' => $r->id]);
    $this->get($link)->assertOk()->assertSee('Stop e-mails');
    $this->get(str_replace('signature=', 'signature=x', $link))->assertForbidden();
    $this->post($link)->assertOk()->assertSee('no more e-mails');
    expect(MessageOptOut::query()->where('channel', 'email')->where('address', 'ama@example.com')->value('how'))->toBe('link');
    $next = $messaging->preview($owner, $lamashegu, 'email', [], 'x');
    expect($next['skipped'])->toBe(['opted_out' => 1]);

    // Only those who keep the church's details may take a number off the stop list.
    $o = MessageOptOut::query()->firstOrFail();
    $this->actingAs($leader)->postJson("/api/message-stops/{$o->id}/remove", ['reason' => 'Asked again'])->assertStatus(422);
    $this->actingAs($owner)->postJson("/api/message-stops/{$o->id}/remove", ['reason' => 'Asked again in person'])->assertOk();
    // Erasing a member takes their addresses off past messages.
    $members->erase($owner, $ama->fresh(), 'Asked to be forgotten');
    expect(MessageRecipient::query()->where('member_id', $ama->id)->whereNotNull('address')->count())->toBe(0);
});
