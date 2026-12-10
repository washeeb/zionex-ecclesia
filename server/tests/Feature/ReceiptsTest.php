<?php

use App\Domain\Events\Events;
use App\Domain\Giving\GivingException;
use App\Domain\Giving\Receipts;
use App\Domain\Members\Members;
use App\Domain\Messages\Messaging;
use App\Models\ReceiptSend;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

// Part 7d: receipts and giving statements by SMS or e-mail, by themselves or by hand; exports of the giving lists.

/** The church's SMS through Arkesel, answering for every number it is given. */
function receiptSms($owner, bool $answer = true): void
{
    app(Messaging::class)->saveSettings($owner, ['sms_provider' => 'arkesel', 'sms_sender' => 'Grace', 'keys' => ['api_key' => 'ark-key-1234'], 'country_code' => '233',
        'audience_rule' => 'agreed']);
    if (! $answer) {
        return;
    }
    Http::fake(['sms.arkesel.com/api/v2/sms/send' => fn (HttpRequest $r) => Http::response(['status' => 'success',
        'data' => array_map(fn ($n) => ['recipient' => $n, 'id' => "id-{$n}"], $r['recipients'])])]);
}

/** Each SMS sent, by number. */
function textsSent(): array
{
    $out = [];
    foreach (Http::recorded() as [$request]) {
        foreach ((array) ($request['recipients'] ?? []) as $n) {
            $out[$n] = $request['message'];
        }
    }

    return $out;
}

function mailsSent(): array
{
    return Mail::mailer('array')->getSymfonyTransport()->messages()->all();
}

it('sends each named gift\'s receipt by itself once switched on, never to those who said no', function () {
    ['owner' => $owner, 'lamashegu' => $lamashegu, 'giving' => $giving, 'fund' => $fund, 'ama' => $ama] = givingChurch();
    $ama->forceFill(['phone' => '0241234567', 'email' => 'ama@example.test'])->save();
    $receipts = app(Receipts::class);
    expect(fn () => $receipts->saveSettings($owner, true, true))->toThrow(GivingException::class, 'SMS provider');
    receiptSms($owner);

    $giving->record($owner, $lamashegu, ['member_id' => $ama->id, 'fund_id' => $fund('Tithe')->id, 'amount_minor' => 5000]);
    expect(ReceiptSend::query()->count())->toBe(0); // off until switched on

    $this->actingAs($owner)->putJson('/api/receipt-settings', ['receipt_sms' => true, 'receipt_email' => true])->assertOk();
    $giving->record($owner, $lamashegu, ['member_id' => $ama->id, 'fund_id' => $fund('Tithe')->id, 'amount_minor' => 12550]);
    $giving->record($owner, $lamashegu, ['fund_id' => $fund('Offering')->id, 'amount_minor' => 1000]); // anonymous: no receipt
    $kofi = app(Members::class)->add($owner, $lamashegu, ['first_name' => 'Kofi', 'last_name' => 'Asante', 'phone' => '0249999999'], stage('member'));
    app(Members::class)->recordConsent($owner, $kofi, 'messages', false, 'form');
    $giving->record($owner, $lamashegu, ['member_id' => $kofi->id, 'fund_id' => $fund('Tithe')->id, 'amount_minor' => 2000]);
    expect(ReceiptSend::query()->pluck('channel')->sort()->values()->all())->toBe(['email', 'sms']);

    expect($receipts->sendDue())->toBe(2)->and($receipts->sendDue())->toBe(0);
    expect(textsSent()['233241234567'])->toContain('Thank you, Ama')->toContain('GHS 125.50')->toContain('Tithe')->toContain('Receipt GCI-GR000002');
    $mail = mailsSent();
    expect($mail)->toHaveCount(1)->and($mail[0]->getOriginalMessage()->getSubject())->toContain('Receipt GCI-GR000002')
        ->and($mail[0]->getOriginalMessage()->getTo()[0]->getAddress())->toBe('ama@example.test');
    $this->actingAs($owner)->getJson('/api/receipts')->assertOk()->assertJsonPath('total', 2)->assertJsonPath('rows.0.status', 'sent')
        ->assertJsonMissing(['address' => 'ama@example.test']);
});

it('sends a receipt by hand to a number typed in, refuses the stop list, and tries a failed one again', function () {
    ['owner' => $owner, 'lamashegu' => $lamashegu, 'bolga' => $bolga, 'giving' => $giving, 'fund' => $fund] = givingChurch();
    receiptSms($owner, answer: false);
    $gift = $giving->record($owner, $lamashegu, ['giver_name' => 'Visitor Yaw', 'fund_id' => $fund('Offering')->id, 'amount_minor' => 3000]);
    $this->actingAs($owner)->postJson("/api/giving/{$gift->id}/send-receipt", ['channel' => 'sms'])->assertStatus(422)->assertJsonFragment(['message' => 'There is no phone number to send it to. Type one in.']);
    app(Messaging::class)->stop($owner, 'sms', '0247777777', 'Asked by phone');
    $this->actingAs($owner)->postJson("/api/giving/{$gift->id}/send-receipt", ['channel' => 'sms', 'to' => '024 777 7777'])->assertStatus(422);
    $this->actingAs($owner)->postJson("/api/giving/{$gift->id}/send-receipt", ['channel' => 'sms', 'to' => '024 555 1234'])->assertOk();

    $clerk = staffWith($owner, 'finance_officer', $bolga, 'bolga-treasurer@example.test');
    $this->actingAs($clerk)->postJson("/api/giving/{$gift->id}/send-receipt", ['channel' => 'email', 'to' => 'yaw@example.test'])->assertStatus(422);

    Http::fake(['sms.arkesel.com/*' => Http::response(['status' => 'error', 'message' => 'Insufficient balance or invalid coverage!'], 402)]);
    app(Receipts::class)->sendDue();
    $r = ReceiptSend::query()->sole();
    expect($r->status)->toBe('failed')->and($r->note)->not->toBeEmpty();
    $this->actingAs($owner)->getJson('/api/receipts?status=failed')->assertJsonPath('rows.0.can_retry', true);
    $this->actingAs($owner)->postJson("/api/receipts/{$r->id}/again")->assertOk();
    expect($r->fresh()->status)->toBe('queued');
});

it('sends the year\'s giving statements to everyone who gave and says who could not get one', function () {
    ['owner' => $owner, 'lamashegu' => $lamashegu, 'giving' => $giving, 'fund' => $fund, 'ama' => $ama] = givingChurch();
    $ama->forceFill(['email' => 'ama@example.test'])->save();
    $members = app(Members::class);
    $kofi = $members->add($owner, $lamashegu, ['first_name' => 'Kofi', 'last_name' => 'Asante'], stage('member'));
    $members->add($owner, $lamashegu, ['first_name' => 'Esi', 'last_name' => 'Nogift', 'email' => 'esi@example.test'], stage('member'));
    $on = now()->startOfYear()->addDays(10)->toDateString();
    foreach ([[$ama, 'Tithe', 100000], [$ama, 'Offering', 2550], [$kofi, 'Tithe', 5000]] as [$m, $f, $a]) {
        $giving->record($owner, $lamashegu, ['member_id' => $m->id, 'fund_id' => $fund($f)->id, 'amount_minor' => $a, 'given_on' => $on]);
    }
    $year = (int) now()->year;
    $this->actingAs($owner)->postJson('/api/statements/send', ['year' => $year, 'channel' => 'email'])->assertOk()
        ->assertJson(['queued' => 1, 'skipped' => ['no_address' => 1]]);
    $this->actingAs($owner)->postJson("/api/members/{$kofi->id}/send-statement", ['year' => $year, 'channel' => 'email'])->assertStatus(422);
    app(Receipts::class)->sendDue();
    $body = mailsSent()[0]->getOriginalMessage()->getTextBody();
    expect($body)->toContain('Tithe: GHS 1,000.00')->toContain('Offering: GHS 25.50')->toContain('Total: GHS 1,025.50');
});

it('sends a ticket\'s receipt when it is paid', function () {
    ['owner' => $owner, 'lamashegu' => $lamashegu] = givingChurch();
    receiptSms($owner);
    app(Receipts::class)->saveSettings($owner, true, false);
    $events = app(Events::class);
    $event = $events->plan($owner, $lamashegu, ['title' => 'Youth camp', 'starts_at' => now()->addWeek()->toIso8601String(), 'registration' => true, 'capacity' => 10]);
    $ticket = $events->addTicket($owner, $event, 'With meals', 5000, null);
    $events->publish($owner, $event->fresh());
    $r = $events->register($owner, $ticket, null, 'Esi Camper', '0240000001', null, 1);
    $events->pay($owner, $r, 'cash', null);
    app(Receipts::class)->sendDue();
    expect(textsSent()['233240000001'])->toContain('Youth camp')->toContain('GHS 50.00')->toContain('Receipt GCI-ER');
});

it('exports gifts and the cash book as the lists show them', function () {
    ['owner' => $owner, 'lamashegu' => $lamashegu, 'giving' => $giving, 'fund' => $fund, 'ama' => $ama] = givingChurch();
    $giving->record($owner, $lamashegu, ['member_id' => $ama->id, 'fund_id' => $fund('Tithe')->id, 'amount_minor' => 12550, 'method' => 'momo', 'reference' => 'MP123']);
    $csv = $this->actingAs($owner)->get('/api/export/gifts?format=csv')->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8')->getContent();
    expect($csv)->toContain('Ama Mensah')->toContain('125.5')->toContain('Mobile money')->toContain('GR000001')->toContain('M00001');
    $this->actingAs($owner)->get('/api/export/gifts?format=xlsx')->assertOk();
    $this->actingAs($owner)->get('/api/export/cashbook?format=csv')->assertOk();
    $this->actingAs($owner)->get('/api/export/pledges?format=csv')->assertOk();
    $this->actingAs($owner)->get('/api/export/onlinepayments?format=csv')->assertOk();
    $this->actingAs($owner)->get('/api/export/receipts?format=csv')->assertOk();
});
