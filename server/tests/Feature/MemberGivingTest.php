<?php

use App\Domain\Events\Events;
use App\Domain\MemberApp\MemberSignIn;
use App\Domain\Members\Members;
use App\Domain\Payments\OnlinePayments;
use App\Models\EventRegistration;
use App\Models\Gift;
use App\Models\GivingFund;
use App\Models\OnlinePayment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

// Part 11b: giving and events in the member app. The existing online payments do the work; the gift lands on the
// member's record, and only the member can look up their own payment.

/** A church with the member app, giving open on Paystack, and Kofi (with an e-mail) signed in at Lamashegu. */
function givingMember(array $features = ['member_app', 'giving']): array
{
    $g = givingChurch($features);
    app(OnlinePayments::class)->saveSettings($g['owner'], ['provider' => 'paystack', 'keys' => ['secret_key' => 'sk_test_secret1'], 'giving_open' => true, 'events_open' => true]);
    $kofi = app(Members::class)->add($g['owner'], $g['lamashegu'], ['first_name' => 'Kofi', 'last_name' => 'Mensah', 'email' => 'kofi@example.test', 'phone' => '0243334444'], stage('member'));
    $account = app(MemberSignIn::class)->accountFor($kofi);
    test()->actingAs($account, 'member');

    return $g + ['kofi' => $kofi, 'account' => $account, 'tithe' => GivingFund::query()->where('name', 'Tithe')->firstOrFail()];
}

/** Paystack, faked: the payment page, then whatever $state says when asked. */
function fakePaystack(string &$state, int $amount): void
{
    Http::fake([
        'api.paystack.co/transaction/initialize' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/abc', 'access_code' => 'abc']]),
        'api.paystack.co/transaction/verify/*' => function () use (&$state, $amount) {
            return Http::response(['status' => true, 'data' => ['status' => $state, 'amount' => $amount, 'currency' => 'GHS', 'id' => 991, 'channel' => 'mobile_money']]);
        },
    ]);
}

it('takes a gift in the app that lands on the member\'s record, with a receipt', function () {
    ['kofi' => $kofi, 'tithe' => $tithe, 'lamashegu' => $lamashegu, 'owner' => $owner, 'giving' => $giving] = givingMember();
    $state = 'ongoing';
    fakePaystack($state, 5000);
    // A gift recorded at the church earlier shows in the member's history too.
    $giving->record($owner, $lamashegu, ['member_id' => $kofi->id, 'fund_id' => $tithe->id, 'amount_minor' => 2000, 'method' => 'cash', 'given_on' => today()->toDateString()]);

    $g = $this->getJson('/my-api/giving')->assertOk()->json();
    expect($g['open'])->toBeTrue()->and(array_column($g['funds'], 'name'))->toContain('Tithe')->and($g['needs_email'])->toBeFalse()
        ->and($g['gifts'])->toHaveCount(1)->and($g['this_year_minor'])->toBe(2000);

    $this->postJson('/my-api/give', ['fund_id' => $tithe->id, 'amount_minor' => 50])->assertStatus(422); // below the least
    $r = $this->postJson('/my-api/give', ['fund_id' => $tithe->id, 'amount_minor' => 5000, 'unit_id' => 'ignored'])->assertCreated()->json();
    expect($r['checkout_url'])->toBe('https://checkout.paystack.com/abc');
    $p = OnlinePayment::query()->where('reference', $r['reference'])->sole();
    expect($p->member_id)->toBe($kofi->id)->and($p->unit_id)->toBe($lamashegu->id)->and($p->name)->toBe('Kofi Mensah');
    Http::assertSent(fn ($req) => str_ends_with($req->url(), '/transaction/initialize') && str_contains($req['callback_url'] ?? '', '/my/payment?ref='));

    $this->getJson("/my-api/payments/{$p->reference}")->assertOk()->assertJsonPath('status', 'pending');
    $state = 'success';
    $this->getJson("/my-api/payments/{$p->reference}")->assertOk()->assertJsonPath('status', 'paid')->assertJsonPath('what', 'Tithe');
    $gift = Gift::query()->where('method', 'online')->sole();
    expect($gift->member_id)->toBe($kofi->id)->and($gift->receipt_no)->not->toBeNull();
    expect($this->getJson('/my-api/giving')->json('this_year_minor'))->toBe(7000);
});

it('shows a member only their own payments and gifts', function () {
    ['tithe' => $tithe, 'owner' => $owner, 'lamashegu' => $lamashegu] = givingMember();
    $state = 'ongoing';
    fakePaystack($state, 5000);
    $ref = $this->postJson('/my-api/give', ['fund_id' => $tithe->id, 'amount_minor' => 5000])->json('reference');

    $yaw = app(Members::class)->add($owner, $lamashegu, ['first_name' => 'Yaw', 'last_name' => 'Boateng', 'email' => 'yaw@example.test'], stage('member'));
    $this->actingAs(app(MemberSignIn::class)->accountFor($yaw), 'member');
    $this->getJson("/my-api/payments/{$ref}")->assertNotFound();
    expect($this->getJson('/my-api/giving')->json('gifts'))->toBe([]);
});

it('says giving is not open without the giving extra, and refuses a gift', function () {
    [, , $add] = memberAppChurch();
    $this->actingAs(app(MemberSignIn::class)->accountFor($add('Ama', '0241112222')), 'member');
    expect($this->getJson('/my-api/giving')->assertOk()->json())->toMatchArray(['open' => false, 'funds' => []]);
    $this->postJson('/my-api/give', ['fund_id' => (string) Str::uuid7(), 'amount_minor' => 5000])->assertStatus(422)
        ->assertJsonPath('message', 'Online giving is not open at the moment.');
});

it('lists events at the member\'s assembly and above, registers them, and takes payment for a paid ticket', function () {
    ['owner' => $owner, 'lamashegu' => $lamashegu, 'district' => $district, 'bolga' => $bolga, 'kofi' => $kofi] = givingMember();
    $events = app(Events::class);
    $camp = $events->plan($owner, $lamashegu, ['title' => 'Youth camp', 'starts_at' => now()->addWeek()->toIso8601String(), 'registration' => true, 'capacity' => 10]);
    $meals = $events->addTicket($owner, $camp, 'With meals', 5000, null);
    $events->publish($owner, $camp->fresh());
    $convention = $events->plan($owner, $district, ['title' => 'District convention', 'starts_at' => now()->addMonth()->toIso8601String(), 'registration' => true]);
    $events->publish($owner, $convention);
    $elsewhere = $events->plan($owner, $bolga, ['title' => 'Bolga harvest', 'starts_at' => now()->addWeek()->toIso8601String(), 'registration' => true]);
    $events->publish($owner, $elsewhere);
    $events->plan($owner, $lamashegu, ['title' => 'Draft retreat', 'starts_at' => now()->addWeek()->toIso8601String(), 'registration' => true]);

    $list = $this->getJson('/my-api/events')->assertOk()->json();
    expect(array_column($list['events'], 'title'))->toBe(['Youth camp', 'District convention'])->and($list['pay_online'])->toBeTrue();

    $this->postJson("/my-api/events/{$elsewhere->id}/register", ['ticket_id' => $elsewhere->tickets()->value('id'), 'seats' => 1])->assertStatus(422);
    $mine = $this->postJson("/my-api/events/{$camp->id}/register", ['ticket_id' => $meals->id, 'seats' => 2])->assertCreated()->json();
    expect($mine)->toMatchArray(['status' => 'confirmed', 'seats' => 2, 'amount_minor' => 10000, 'needs_payment' => true])->and($mine['code'])->not->toBeNull();
    $this->postJson("/my-api/events/{$camp->id}/register", ['ticket_id' => $meals->id, 'seats' => 1])->assertStatus(422); // already registered
    $r = EventRegistration::query()->findOrFail($mine['id']);
    expect($r->member_id)->toBe($kofi->id)->and($r->registered_by)->toBeNull();
    expect(DB::table('audit_events')->where('action', 'event_registration.confirmed')->value('actor_name'))->toBe('Member '.$kofi->reference());

    $state = 'success';
    fakePaystack($state, 10000);
    $ref = $this->postJson("/my-api/registrations/{$r->id}/pay")->assertCreated()->json('reference');
    $this->getJson("/my-api/payments/{$ref}")->assertOk()->assertJsonPath('status', 'paid')->assertJsonPath('what', 'Youth camp');
    $after = collect($this->getJson('/my-api/events')->json('events'))->firstWhere('title', 'Youth camp');
    expect($after['mine'])->toMatchArray(['paid' => true, 'needs_payment' => false])->and($after['mine']['receipt_no'])->not->toBeNull();
});
