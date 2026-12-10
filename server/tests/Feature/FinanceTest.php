<?php

use App\Domain\Giving\Finance;
use App\Domain\Giving\GivingException;
use App\Models\FinanceCategory;
use App\Models\FinanceEntry;
use App\Models\GivingFund;
use App\Models\Remittance;

// Part 7b: church accounts. Entries never change; expenses over the limit need a second person; remittances go up.

function financeChurch(): array
{
    $g = givingChurch();
    $finance = app(Finance::class);
    $finance->addUsualCategories($g['owner']);
    $cat = fn (string $name) => FinanceCategory::query()->where('name', $name)->firstOrFail();
    $cash = $finance->saveAccount($g['owner'], null, $g['lamashegu'], ['name' => 'Cash box', 'kind' => 'cash']);
    $bank = $finance->saveAccount($g['owner'], null, $g['lamashegu'], ['name' => 'GCB current', 'kind' => 'bank', 'provider' => 'GCB', 'number_end' => '00123456']);

    return $g + compact('finance', 'cat', 'cash', 'bank');
}

it('waits for a second person on expenses over the limit, keeps cash from going below nothing, and reverses without changing', function () {
    ['owner' => $owner, 'lamashegu' => $lamashegu, 'finance' => $finance, 'cat' => $cat, 'cash' => $cash, 'bank' => $bank] = financeChurch();
    expect(fn () => $finance->saveAccount($owner, null, $lamashegu, ['name' => 'GCB current', 'kind' => 'bank']))->toThrow(GivingException::class, 'already has')
        ->and($bank->number_end)->toBe('3456');
    $today = today()->toDateString();

    $finance->record($owner, ['money_account_id' => $cash->id, 'kind' => 'giving', 'amount_minor' => 50000, 'on' => $today]);
    expect(fn () => $finance->record($owner, ['money_account_id' => $cash->id, 'kind' => 'income', 'amount_minor' => 100, 'on' => $today]))
        ->toThrow(GivingException::class, 'income is from');

    // A new church: every expense waits (limit 0). Then a limit of GHS 200.
    $fuel = $finance->record($owner, ['money_account_id' => $cash->id, 'kind' => 'expense', 'category_id' => $cat('Transport')->id, 'amount_minor' => 15000, 'on' => $today, 'party' => 'Shell']);
    expect($fuel->status)->toBe('waiting')->and($finance->balances([$cash->id])[$cash->id])->toBe(50000)
        ->and(fn () => $finance->approve($owner, $fuel))->toThrow(GivingException::class, 'Someone other than');
    $approver = staffWith($owner, 'finance_approver', $lamashegu, 'approver@zoe.test');
    $this->actingAs($approver)->getJson('/api/portal')->assertOk()->assertJsonFragment(['label' => 'Payments waiting for your approval', 'count' => 1, 'url' => '/cash-book?status=waiting', 'urgent' => true]);
    $this->actingAs($approver)->getJson('/api/finance/entries?status=waiting')->assertOk()->assertJsonPath('rows.0.can_decide', true);
    $finance->approve($approver, $fuel->fresh());
    expect($finance->balances([$cash->id])[$cash->id])->toBe(35000);

    $finance->saveSettings($owner, ['approval_over_minor' => 20000]);
    $bulbs = $finance->record($owner, ['money_account_id' => $cash->id, 'kind' => 'expense', 'category_id' => $cat('Utilities')->id, 'amount_minor' => 5000, 'on' => $today]);
    expect($bulbs->status)->toBe('posted')
        ->and(fn () => $finance->transfer($owner, $cash->id, $bank->id, 30001, $today, null))->toThrow(GivingException::class, 'holds less');
    $roof = $finance->record($owner, ['money_account_id' => $bank->id, 'kind' => 'expense', 'category_id' => $cat('Building and repairs')->id, 'amount_minor' => 90000, 'on' => $today]);
    $finance->reject($approver, $roof, 'No quotation attached');
    expect($roof->fresh()->status)->toBe('rejected');

    $pair = $finance->transfer($owner, $cash->id, $bank->id, 20000, $today, 'Banked');
    expect($finance->balances([$cash->id, $bank->id]))->toBe([$cash->id => 10000, $bank->id => 20000]);
    $finance->reverse($owner, FinanceEntry::query()->where('pair_id', $pair)->firstOrFail(), 'Wrong account');
    expect($finance->balances([$cash->id, $bank->id]))->toBe([$cash->id => 30000, $bank->id => 0])
        ->and(fn () => $finance->reverse($owner, $bulbs, 'x'))->toThrow(GivingException::class, 'Say why')
        ->and(FinanceEntry::query()->where('kind', 'transfer')->count())->toBe(4);
});

it('sends a remittance up by the church\'s rule, the place above confirms it, and the statement counts it once', function () {
    ['owner' => $owner, 'district' => $district, 'lamashegu' => $lamashegu, 'giving' => $giving, 'finance' => $finance, 'cat' => $cat, 'cash' => $cash, 'ama' => $ama] = financeChurch();
    $today = today()->toDateString();
    $period = today()->format('Y-m');
    $giving->record($owner, $lamashegu, ['member_id' => $ama->id, 'fund_id' => GivingFund::query()->where('name', 'Tithe')->value('id'), 'amount_minor' => 100000,
        'method' => 'cash', 'given_on' => $today]);
    $finance->record($owner, ['money_account_id' => $cash->id, 'kind' => 'giving', 'amount_minor' => 100000, 'on' => $today]);
    $finance->saveSettings($owner, ['approval_over_minor' => 0, 'remit_percent' => 10, 'remit_to' => 'district']);

    $this->actingAs($owner)->getJson("/api/remittances/due?unit_id={$lamashegu->id}&period={$period}")->assertOk()
        ->assertJsonPath('due_minor', 10000)->assertJsonPath('to.name', 'Tamale District');
    expect(fn () => $finance->sendRemittance($owner, $cash, ['to_unit_id' => $lamashegu->id, 'period' => $period, 'amount_minor' => 10000, 'sent_on' => $today, 'method' => 'cash']))
        ->toThrow(GivingException::class, 'above');
    $r = $finance->sendRemittance($owner, $cash, ['to_unit_id' => $district->id, 'period' => $period, 'amount_minor' => 10000, 'sent_on' => $today, 'method' => 'momo',
        'reference' => 'MP1.22']);
    expect($finance->balances([$cash->id])[$cash->id])->toBe(90000);

    $treasurer = staffWith($owner, 'finance_officer', $district, 'district@zoe.test');
    $districtBank = $finance->saveAccount($treasurer, null, $district, ['name' => 'District bank', 'kind' => 'bank']);
    expect(fn () => $finance->receiveRemittance($treasurer, $r, $cash->id))->toThrow(GivingException::class);
    $this->actingAs($treasurer)->getJson('/api/remittances?status=sent')->assertOk()->assertJsonPath('rows.0.can_receive', true)->assertJsonPath('rows.0.can_withdraw', true);
    $finance->receiveRemittance($treasurer, $r, $districtBank->id);
    expect($r->fresh()->status)->toBe('received')->and($finance->balances([$districtBank->id])[$districtBank->id])->toBe(10000)
        ->and(fn () => $finance->withdrawRemittance($owner, $r->fresh(), 'Sent twice'))->toThrow(GivingException::class, 'not yet received');

    // The assembly alone: giving 1000 in, remittance 100 out. The district with the assembly: the remittance stays inside.
    $this->actingAs($owner)->getJson("/api/finance/statement?unit_id={$lamashegu->id}&from={$today}&to={$today}")->assertOk()
        ->assertJsonPath('total_in_minor', 100000)->assertJsonPath('remittances_out_minor', 10000)->assertJsonPath('surplus_minor', 90000);
    $this->actingAs($owner)->getJson("/api/finance/statement?unit_id={$district->id}&from={$today}&to={$today}")->assertOk()
        ->assertJsonPath('remittances_in_minor', 0)->assertJsonPath('remittances_out_minor', 0)->assertJsonPath('surplus_minor', 100000);

    $again = $finance->sendRemittance($owner, $cash, ['to_unit_id' => $district->id, 'period' => $period, 'amount_minor' => 500, 'sent_on' => $today, 'method' => 'cash']);
    $finance->withdrawRemittance($owner, $again, 'Sent twice');
    expect($again->fresh()->status)->toBe('withdrawn')->and($finance->balances([$cash->id])[$cash->id])->toBe(90000)
        ->and(Remittance::query()->count())->toBe(2);
});

it('compares a budget with what was spent, and keeps each place to its own accounts', function () {
    ['owner' => $owner, 'lamashegu' => $lamashegu, 'bolga' => $bolga, 'finance' => $finance, 'cat' => $cat, 'bank' => $bank] = financeChurch();
    $finance->saveSettings($owner, ['approval_over_minor' => 1000000]);
    $finance->record($owner, ['money_account_id' => $bank->id, 'kind' => 'expense', 'category_id' => $cat('Utilities')->id, 'amount_minor' => 30000, 'on' => today()->toDateString()]);
    $year = today()->year;
    $this->actingAs($owner)->putJson('/api/finance/budget', ['unit_id' => $lamashegu->id, 'year' => $year, 'amounts' => [$cat('Utilities')->id => 120000]])
        ->assertOk()->assertJsonPath('changed', 1);
    $row = collect($this->actingAs($owner)->getJson("/api/finance/budget?unit_id={$lamashegu->id}&year={$year}")->assertOk()->json('rows'))->firstWhere('name', 'Utilities');
    expect($row)->toMatchArray(['budget_minor' => 120000, 'actual_minor' => 30000]);

    $bolgaTreasurer = staffWith($owner, 'finance_officer', $bolga, 'bolga@zoe.test');
    expect(fn () => $finance->record($bolgaTreasurer, ['money_account_id' => $bank->id, 'kind' => 'income', 'category_id' => $cat('Sales')->id, 'amount_minor' => 100,
        'on' => today()->toDateString()]))->toThrow(GivingException::class, 'may not keep')
        ->and(fn () => $finance->addUsualCategories($bolgaTreasurer))->toThrow(GivingException::class, 'church-wide');
    $this->actingAs($bolgaTreasurer)->getJson('/api/finance/entries')->assertOk()->assertJsonPath('total', 0);
    $this->actingAs($bolgaTreasurer)->getJson("/api/finance/statement?unit_id={$lamashegu->id}&from=2026-01-01&to=2026-12-31")->assertStatus(422);
    $this->actingAs($bolgaTreasurer)->getJson('/api/finance/options')->assertOk()->assertJsonCount(0, 'accounts');
});
