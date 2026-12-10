<?php

use App\Domain\Events\Events;
use App\Domain\Payments\OnlinePayments;
use App\Domain\Payments\PaymentException;
use App\Models\EventRegistration;
use App\Models\Gift;
use App\Models\GivingFund;
use App\Models\OnlinePayment;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

// Part 7c: paying online through Hubtel, Paystack, Flutterwave or the church's own gateway. Nothing is recorded until
// Zoe has asked the provider itself and the amount and currency match; then it is recorded once.

/** A giving church whose online giving is open with the given provider and keys. */
function payingChurch(string $provider, array $keys): array
{
    $g = givingChurch();
    app(OnlinePayments::class)->saveSettings($g['owner'], ['provider' => $provider, 'keys' => $keys, 'giving_open' => true, 'events_open' => true]);

    return $g + ['tithe' => GivingFund::query()->where('name', 'Tithe')->firstOrFail()];
}

it('stays shut on a licence without giving', function () {
    churchWithAssemblies();
    $this->get('/give')->assertOk()->assertSee('Online giving is not open');
});

it('stays shut without the keys, and never shows a key back', function () {
    ['owner' => $owner] = givingChurch();
    expect(fn () => app(OnlinePayments::class)->saveSettings($owner, ['provider' => 'paystack', 'keys' => [], 'giving_open' => true]))
        ->toThrow(PaymentException::class, 'Fill in every key');
    app(OnlinePayments::class)->saveSettings($owner, ['provider' => 'paystack', 'keys' => ['secret_key' => 'sk_test_secret1'], 'giving_open' => false]);
    $this->get('/give')->assertSee('Online giving is not open');
    $this->actingAs($owner)->getJson('/api/payment-settings')->assertOk()->assertJsonPath('saved.secret_key', true)->assertJsonMissing(['sk_test_secret1']);
    // A blank key keeps the saved one.
    $this->actingAs($owner)->putJson('/api/payment-settings', ['provider' => 'paystack', 'keys' => ['secret_key' => ''], 'giving_open' => true])->assertOk();
    $this->get('/give')->assertOk()->assertSee('Continue to pay')->assertSee('Tithe');
    expect(fn () => app(OnlinePayments::class)->saveSettings($owner, ['provider' => 'custom', 'keys' => ['start_url' => 'http://pay.example.test', 'status_url' => 'https://x',
        'token' => 't', 'webhook_secret' => 's']]))->toThrow(PaymentException::class, 'https://');
});

it('takes a gift through Paystack, records it once with a receipt, and believes only Paystack itself', function () {
    ['lamashegu' => $lamashegu, 'tithe' => $tithe, 'owner' => $owner] = payingChurch('paystack', ['secret_key' => 'sk_test_secret1']);
    $state = 'ongoing';
    Http::fake([
        'api.paystack.co/transaction/initialize' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/abc', 'access_code' => 'abc']]),
        'api.paystack.co/transaction/verify/*' => function () use (&$state) {
            return Http::response(['status' => true, 'data' => ['status' => $state, 'amount' => 12550, 'currency' => 'GHS', 'id' => 991, 'channel' => 'mobile_money']]);
        },
    ]);

    $this->post('/give', ['fund_id' => $tithe->id, 'unit_id' => $lamashegu->id, 'amount' => '125.50', 'name' => 'Kofi Online'])->assertRedirect()
        ->assertSessionHas('pay_error'); // Paystack needs an e-mail address
    $this->post('/give', ['fund_id' => $tithe->id, 'unit_id' => $lamashegu->id, 'amount' => '125.50', 'name' => 'Kofi Online', 'email' => 'kofi@example.test'])
        ->assertRedirect('https://checkout.paystack.com/abc');
    $p = OnlinePayment::query()->firstOrFail();
    expect($p->amount_minor)->toBe(12550)->and($p->status)->toBe('pending');
    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/transaction/initialize') && $r['amount'] === 12550 && $r['reference'] === $p->reference
        && $r->hasHeader('Authorization', 'Bearer sk_test_secret1'));

    // Coming back before Paystack is sure: still waiting, nothing recorded.
    $this->get("/give/done?ref={$p->reference}")->assertOk()->assertSee('waiting for the payment provider');
    expect(Gift::query()->count())->toBe(0);

    // A notice that is not signed by Paystack changes nothing.
    $body = json_encode(['event' => 'charge.success', 'data' => ['reference' => $p->reference]]);
    $this->call('POST', '/payments/notice/paystack', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_PAYSTACK_SIGNATURE' => 'forged'], $body)->assertNotFound();

    $state = 'success';
    $this->call('POST', '/payments/notice/paystack', [], [], [], ['CONTENT_TYPE' => 'application/json',
        'HTTP_X_PAYSTACK_SIGNATURE' => hash_hmac('sha512', $body, 'sk_test_secret1')], $body)->assertOk();
    $this->get("/give/done?ref={$p->reference}")->assertOk()->assertSee('Thank you')->assertSee('GCI-GR000001');
    app(OnlinePayments::class)->settle($p->fresh());
    $gift = Gift::query()->sole();
    expect($gift->only(['amount_minor', 'method', 'giver_name', 'unit_id', 'fund_id', 'receipt_no', 'recorded_by']))->toBe(['amount_minor' => 12550, 'method' => 'online',
        'giver_name' => 'Kofi Online', 'unit_id' => $lamashegu->id, 'fund_id' => $tithe->id, 'receipt_no' => 'GCI-GR000001', 'recorded_by' => null])
        ->and($p->fresh()->only(['status', 'channel', 'provider_ref']))->toBe(['status' => 'paid', 'channel' => 'momo', 'provider_ref' => '991']);
    $this->actingAs($owner)->getJson('/api/online-payments')->assertOk()->assertJsonPath('rows.0.receipt_no', 'GCI-GR000001')->assertJsonPath('rows.0.status', 'paid');
    $this->actingAs($owner)->getJson('/api/giving?q=GR000001')->assertJsonPath('rows.0.method', 'online');
});

it('keeps a Flutterwave payment for a different amount apart, records nothing, and puts it on the to-do list', function () {
    ['lamashegu' => $lamashegu, 'tithe' => $tithe, 'owner' => $owner] = payingChurch('flutterwave', ['secret_key' => 'FLWSECK_TEST-1', 'webhook_hash' => 'my-hash']);
    Http::fake([
        'api.flutterwave.com/v3/payments' => Http::response(['status' => 'success', 'data' => ['link' => 'https://checkout.flutterwave.com/pay/x1']]),
        'api.flutterwave.com/v3/transactions/verify_by_reference*' => Http::response(['status' => 'success', 'data' => ['status' => 'successful', 'amount' => 10,
            'currency' => 'GHS', 'id' => 55, 'payment_type' => 'card']]),
    ]);
    $this->post('/give', ['fund_id' => $tithe->id, 'unit_id' => $lamashegu->id, 'amount' => '100', 'email' => 'anon@example.test'])
        ->assertRedirect('https://checkout.flutterwave.com/pay/x1');
    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/v3/payments') && $r['amount'] === '100.00');
    $p = OnlinePayment::query()->firstOrFail();
    $body = json_encode(['event' => 'charge.completed', 'data' => ['tx_ref' => $p->reference]]);
    $this->call('POST', '/payments/notice/flutterwave', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_VERIF_HASH' => 'wrong'], $body)->assertNotFound();
    $this->call('POST', '/payments/notice/flutterwave', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_VERIF_HASH' => 'my-hash'], $body)->assertOk();
    expect($p->fresh()->status)->toBe('mismatch')->and(Gift::query()->count())->toBe(0);
    $this->actingAs($owner)->getJson('/api/portal')->assertJsonFragment(['label' => 'Online payments with an unexpected amount', 'count' => 1]);
});

it('takes a gift through Hubtel, whose notices are not signed, by asking Hubtel', function () {
    ['lamashegu' => $lamashegu, 'tithe' => $tithe] = payingChurch('hubtel', ['api_id' => 'id1', 'api_key' => 'key1', 'merchant_account' => '2020202']);
    Http::fake([
        'payproxyapi.hubtel.com/items/initiate' => Http::response(['responseCode' => '0000', 'data' => ['checkoutUrl' => 'https://pay.hubtel.com/c1', 'checkoutId' => 'c1']]),
        'api-txnstatus.hubtel.com/transactions/2020202/status*' => Http::response(['responseCode' => '0000', 'message' => 'Successful',
            'data' => ['status' => 'Paid', 'amount' => 20, 'transactionId' => 'T9', 'paymentMethod' => 'mobilemoney']]),
    ]);
    $this->post('/give', ['fund_id' => $tithe->id, 'unit_id' => $lamashegu->id, 'amount' => '20'])->assertRedirect('https://pay.hubtel.com/c1');
    $p = OnlinePayment::query()->firstOrFail();
    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'items/initiate') && $r['clientReference'] === $p->reference && $r['merchantAccountNumber'] === '2020202'
        && $r['totalAmount'] == 20 && str_ends_with($r['callbackUrl'], '/payments/notice/hubtel'));
    $this->postJson('/payments/notice/hubtel', ['ResponseCode' => '0000', 'Data' => ['ClientReference' => $p->reference, 'Status' => 'Success']])->assertOk();
    expect($p->fresh()->status)->toBe('paid')->and(Gift::query()->sole()->receipt_no)->toBeNull(); // anonymous: no receipt
});

it('pays an event ticket through a signed link and the church\'s own gateway', function () {
    ['owner' => $owner, 'lamashegu' => $lamashegu] = payingChurch('custom', ['start_url' => 'https://pay.example.test/start', 'status_url' => 'https://pay.example.test/state',
        'token' => 'tok', 'webhook_secret' => 'whs']);
    $events = app(Events::class);
    $event = $events->plan($owner, $lamashegu, ['title' => 'Youth camp', 'starts_at' => now()->addWeek()->toIso8601String(), 'registration' => true, 'capacity' => 10]);
    $ticket = $events->addTicket($owner, $event, 'With meals', 5000, null);
    $events->publish($owner, $event->fresh());
    $r = $events->register($owner, $ticket, null, 'Esi Camper', '0240000001', null, 1);
    Http::fake([
        'pay.example.test/start' => Http::response(['checkout_url' => 'https://pay.example.test/c/77', 'provider_ref' => 'P77']),
        'pay.example.test/state*' => Http::response(['status' => 'paid', 'amount_minor' => 5000, 'currency' => 'GHS', 'channel' => 'momo']),
    ]);

    $url = $this->actingAs($owner)->postJson("/api/event-registrations/{$r->id}/pay-link")->assertOk()->json('url');
    $this->get("/pay/event/{$r->id}")->assertForbidden(); // unsigned
    auth()->logout();
    $this->get($url)->assertOk()->assertSee('Esi Camper')->assertSee('50.00');
    $this->post($url)->assertRedirect('https://pay.example.test/c/77');
    Http::assertSent(fn (HttpRequest $q) => $q->url() === 'https://pay.example.test/start' && $q['amount_minor'] === 5000 && $q->hasHeader('Authorization', 'Bearer tok'));
    $p = OnlinePayment::query()->firstOrFail();
    $body = json_encode(['reference' => $p->reference]);
    $this->call('POST', '/payments/notice/custom', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_ZOE_SIGNATURE' => hash_hmac('sha256', $body, 'whs')], $body)->assertOk();
    $r = EventRegistration::query()->findOrFail($r->id);
    expect($r->only(['paid_by', 'payment_ref']))->toBe(['paid_by' => 'online', 'payment_ref' => 'P77'])->and($r->receipt_no)->toStartWith('GCI-ER')
        ->and(Gift::query()->count())->toBe(0);
    $this->get($url)->assertSee('already paid');
});

it('asks again about payments still waiting, and gives up after two days', function () {
    ['lamashegu' => $lamashegu, 'tithe' => $tithe] = payingChurch('paystack', ['secret_key' => 'sk_test_secret1']);
    Http::fake([
        'api.paystack.co/transaction/initialize' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/q', 'access_code' => 'q']]),
        'api.paystack.co/transaction/verify/*' => Http::response(['status' => true, 'data' => ['status' => 'abandoned', 'amount' => 500, 'currency' => 'GHS']]),
    ]);
    foreach (['a@example.test', 'b@example.test'] as $email) {
        $this->post('/give', ['fund_id' => $tithe->id, 'unit_id' => $lamashegu->id, 'amount' => '5', 'email' => $email]);
    }
    [$old, $new] = OnlinePayment::query()->orderBy('email')->get()->all();
    $old->forceFill(['created_at' => now()->subDays(3)])->saveQuietly();
    $new->forceFill(['created_at' => now()->subMinutes(10)])->saveQuietly();
    expect(app(OnlinePayments::class)->settleWaiting())->toBe(2)
        ->and([$old->fresh()->status, $new->fresh()->status])->toBe(['expired', 'failed']);
});
