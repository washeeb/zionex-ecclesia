<?php

use App\Models\Church;
use App\Models\FinanceEntry;
use App\Models\Member;

// Owner, 2026-12-10: every number the church hands out starts with its own code, so no two churches share one.

it('suggests a code from the church\'s initials and lets the church change it', function () {
    expect(Church::suggestCode('Grace Chapel International'))->toBe('GCI')
        ->and(Church::suggestCode('The Church of Pentecost'))->toBe('TCOP')
        ->and(Church::suggestCode('Zion'))->toBe('ZIO')
        ->and(Church::suggestCode('!'))->toBe('CH');

    ['church' => $church, 'owner' => $owner, 'lamashegu' => $lamashegu, 'giving' => $giving, 'fund' => $fund, 'ama' => $ama] = givingChurch();
    expect($church->code)->toBe('GCI')->and($ama->reference())->toBe('GCI-M00001');
    $this->actingAs($owner)->getJson('/api/church')->assertOk()->assertJsonPath('code', 'GCI');

    $gift = fn () => $giving->record($owner, $lamashegu, ['member_id' => $ama->id, 'fund_id' => $fund('Tithe')->id, 'amount_minor' => 1000,
        'method' => 'cash', 'given_on' => today()->toDateString()]);
    $first = $gift();
    expect($first->receipt_no)->toBe('GCI-GR000001');

    $this->actingAs($owner)->patchJson('/api/church', ['code' => 'G'])->assertStatus(422);
    $this->actingAs($owner)->patchJson('/api/church', ['code' => 'G-1'])->assertStatus(422);
    $this->actingAs($owner)->patchJson('/api/church', ['code' => ' gcc '])->assertOk()->assertJsonPath('code', 'GCC');

    // A receipt already given keeps its number; the next one carries the new code and goes on counting.
    expect($gift()->receipt_no)->toBe('GCC-GR000002')->and($first->fresh()->receipt_no)->toBe('GCI-GR000001')
        ->and(Member::query()->findOrFail($ama->id)->reference())->toBe('GCC-M00001');

    // The member is still found by the number however it is typed.
    foreach (['GCC-M00001', 'GCI-M00001', 'M00001', 'm1', '1'] as $q) {
        $this->actingAs($owner)->getJson('/api/members?q='.urlencode($q))->assertOk()->assertJsonPath('total', 1);
    }
    expect(Member::numberFrom('GCC-M00042'))->toBe(42)->and(Member::numberFrom('Ama'))->toBeNull();
});

it('numbers cash book vouchers, offering counts and remittances', function () {
    ['owner' => $owner, 'district' => $district, 'lamashegu' => $lamashegu, 'giving' => $giving, 'fund' => $fund, 'finance' => $finance, 'cat' => $cat, 'cash' => $cash]
        = financeChurch();
    $today = today()->toDateString();
    $finance->saveSettings($owner, ['approval_over_minor' => 100000]);

    $in = $finance->record($owner, ['money_account_id' => $cash->id, 'kind' => 'giving', 'amount_minor' => 50000, 'on' => $today]);
    $out = $finance->record($owner, ['money_account_id' => $cash->id, 'kind' => 'expense', 'category_id' => $cat('Transport')->id, 'amount_minor' => 2000, 'on' => $today]);
    expect([$in->voucher_no, $out->voucher_no])->toBe(['GCI-RV000001', 'GCI-PV000001']);
    $finance->reverse($owner, $out, 'Entered twice');
    expect(FinanceEntry::query()->where('reverses_id', $out->id)->value('voucher_no'))->toBe('GCI-RV000002');

    $count = $giving->saveCount($owner, null, $lamashegu, ['counted_on' => $today, 'lines' => [['fund_id' => $fund('Offering')->id, 'amount_minor' => 500]]]);
    expect($count->number)->toBe('GCI-OC000001');

    $r = $finance->sendRemittance($owner, $cash, ['to_unit_id' => $district->id, 'period' => today()->format('Y-m'), 'amount_minor' => 1000, 'sent_on' => $today, 'method' => 'cash']);
    expect($r->number)->toBe('GCI-RM000001');

    $this->actingAs($owner)->getJson('/api/finance/entries')->assertOk()->assertJsonFragment(['voucher_no' => 'GCI-PV000001']);
    $this->actingAs($owner)->getJson('/api/remittances')->assertOk()->assertJsonPath('rows.0.number', 'GCI-RM000001');
    $this->actingAs($owner)->getJson('/api/offering-counts')->assertOk()->assertJsonPath('rows.0.number', 'GCI-OC000001');
});
