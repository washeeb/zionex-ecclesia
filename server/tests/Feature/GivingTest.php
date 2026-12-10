<?php

use App\Domain\Giving\Giving;
use App\Domain\Giving\GivingException;
use App\Domain\Members\Members;
use App\Domain\Staff\RoleService;
use App\Domain\Staff\StaffException;
use App\Models\Gift;
use App\Models\GivingFund;
use App\Security\Authorizer;

// Part 7a: giving, a paid extra. Off unless the licence names it; gifts never change; counts need a second person.

function givingChurch(): array
{
    [$church, $owner, $district, $lamashegu, $bolga] = churchWithAssemblies(['features' => ['giving']]);
    $giving = app(Giving::class);
    $giving->addUsualFunds($owner);
    $fund = fn (string $name) => GivingFund::query()->where('name', $name)->firstOrFail();
    $ama = app(Members::class)->add($owner, $lamashegu, ['first_name' => 'Ama', 'last_name' => 'Mensah'], stage('member'));

    return compact('church', 'owner', 'district', 'lamashegu', 'bolga', 'giving', 'fund', 'ama');
}

it('stays shut, even for a super admin, until the licence names giving', function () {
    [$church, $owner] = churchWithAssemblies();
    expect(app(Authorizer::class)->allows($owner, 'giving.view'))->toBeFalse()
        ->and(fn () => app(Giving::class)->addUsualFunds($owner))->toThrow(GivingException::class);
    $this->actingAs($owner)->getJson('/api/giving/options')->assertForbidden();
    $this->actingAs($owner)->getJson('/api/roles')->assertJsonMissing(['key' => 'giving.view']);
    $this->actingAs($owner)->getJson('/api/account/access')->assertJsonMissing(['giving.record']);
    expect(fn () => app(RoleService::class)->create($owner, 'Treasurer', ['giving.view']))->toThrow(StaffException::class, 'paid option');
});

it('records gifts with receipt numbers in turn, reverses a mistake without changing it, and shows a year\'s statement', function () {
    ['owner' => $owner, 'lamashegu' => $lamashegu, 'giving' => $giving, 'fund' => $fund, 'ama' => $ama] = givingChurch();
    $on = today()->toDateString();

    $tithe = $giving->record($owner, $lamashegu, ['member_id' => $ama->id, 'fund_id' => $fund('Tithe')->id, 'amount_minor' => 50000, 'method' => 'cash', 'given_on' => $on]);
    $seed = $giving->record($owner, $lamashegu, ['giver_name' => 'Kwame Visitor', 'fund_id' => $fund('Special seed')->id, 'amount_minor' => 2000, 'method' => 'momo',
        'reference' => 'MP2412.1234', 'given_on' => $on]);
    $loose = $giving->record($owner, $lamashegu, ['fund_id' => $fund('Offering')->id, 'amount_minor' => 1500, 'method' => 'cash', 'given_on' => $on]);
    expect([$tithe->receipt_no, $seed->receipt_no, $loose->receipt_no])->toBe(['GR000001', 'GR000002', null])
        ->and(fn () => $giving->record($owner, $lamashegu, ['member_id' => $ama->id, 'fund_id' => $fund('Tithe')->id, 'amount_minor' => 100, 'method' => 'momo',
            'given_on' => $on]))->toThrow(GivingException::class, 'transaction ID')
        ->and(fn () => $giving->record($owner, $lamashegu, ['member_id' => $ama->id, 'fund_id' => $fund('Tithe')->id, 'amount_minor' => 100, 'method' => 'cash',
            'given_on' => today()->addDay()->toDateString()]))->toThrow(GivingException::class, 'up to today');

    $giving->reverse($owner, $seed, 'Entered twice');
    expect(fn () => $giving->reverse($owner, $seed->fresh(), 'Again'))->toThrow(GivingException::class, 'already reversed')
        ->and($seed->fresh()->amount_minor)->toBe(2000)
        ->and((int) Gift::query()->sum('amount_minor'))->toBe(51500);

    $this->actingAs($owner)->getJson("/api/members/{$ama->id}/statement?year=".today()->year)->assertOk()
        ->assertJsonPath('total_minor', 50000)->assertJsonPath('funds.0.fund', 'Tithe')->assertJsonPath('gifts.0.receipt_no', 'GR000001');
    $this->actingAs($owner)->getJson('/api/giving?q=GR000002')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('rows.0.can_reverse', false);
});

it('needs a second person to confirm a count, checks the cash adds up, then posts a gift per fund', function () {
    ['owner' => $owner, 'lamashegu' => $lamashegu, 'giving' => $giving, 'fund' => $fund] = givingChurch();
    $treasurer = staffWith($owner, 'finance_officer', $lamashegu, 'treasurer@example.test');
    $cash = ['5000' => 2, '1000' => 3, '50' => 4]; // 132.00
    $lines = fn (int $thanks) => [['fund_id' => $fund('Offering')->id, 'amount_minor' => 10000], ['fund_id' => $fund('Thanksgiving')->id, 'amount_minor' => $thanks]];
    $count = $giving->saveCount($owner, null, $lamashegu, ['counted_on' => today()->toDateString(), 'service' => 'Sunday first service',
        'notes_coins' => $cash, 'lines' => $lines(3000)]);

    expect(fn () => $giving->confirmCount($owner, $count->fresh()))->toThrow(GivingException::class, 'Someone other than')
        ->and(fn () => $giving->confirmCount($treasurer, $count->fresh()))->toThrow(GivingException::class, 'do not add up');
    $giving->saveCount($owner, $count->fresh(), $lamashegu, ['counted_on' => today()->toDateString(), 'notes_coins' => $cash, 'lines' => $lines(3200)]);
    // Changing the figures makes you the counter: the treasurer's own change needs someone else to confirm.
    $giving->saveCount($treasurer, $count->fresh(), $lamashegu, ['counted_on' => today()->toDateString(), 'notes_coins' => $cash, 'lines' => $lines(3200)]);
    expect(fn () => $giving->confirmCount($treasurer, $count->fresh()))->toThrow(GivingException::class, 'last changed');
    $giving->saveCount($owner, $count->fresh(), $lamashegu, ['counted_on' => today()->toDateString(), 'notes_coins' => $cash, 'lines' => $lines(3200)]);
    $this->actingAs($treasurer)->postJson("/api/offering-counts/{$count->id}/confirm")->assertOk()->assertJsonPath('status', 'confirmed');
    expect(Gift::query()->where('count_id', $count->id)->pluck('amount_minor')->sort()->values()->all())->toBe([3200, 10000])
        ->and(fn () => $giving->saveCount($owner, $count->fresh(), $lamashegu, ['lines' => []]))->toThrow(GivingException::class, 'confirmed');

    $month = today()->format('Y-m');
    $this->actingAs($treasurer)->getJson('/api/giving/totals?from='.today()->startOfMonth()->toDateString().'&to='.today()->toDateString())->assertOk()
        ->assertJsonFragment(['fund' => 'Offering', 'month' => $month, 'amount_minor' => 10000]);
});

it('keeps pledges and shows how far they have come; each place sees only its own giving', function () {
    ['owner' => $owner, 'lamashegu' => $lamashegu, 'bolga' => $bolga, 'giving' => $giving, 'fund' => $fund, 'ama' => $ama] = givingChurch();
    $building = $fund('Building fund');
    $pledge = $giving->pledge($owner, ['member_id' => $ama->id, 'fund_id' => $building->id, 'amount_minor' => 100000, 'pledged_on' => today()->toDateString(),
        'due_on' => today()->addMonths(6)->toDateString()]);
    $giving->record($owner, $lamashegu, ['member_id' => $ama->id, 'fund_id' => $building->id, 'amount_minor' => 25000, 'method' => 'bank', 'reference' => 'TRF-88',
        'given_on' => today()->toDateString(), 'pledge_id' => $pledge->id]);
    expect(fn () => $giving->record($owner, $lamashegu, ['member_id' => $ama->id, 'fund_id' => $fund('Tithe')->id, 'amount_minor' => 100, 'method' => 'cash',
        'given_on' => today()->toDateString(), 'pledge_id' => $pledge->id]))->toThrow(GivingException::class, 'open pledge');
    $giving->record($owner, $bolga, ['fund_id' => $fund('Offering')->id, 'amount_minor' => 700, 'method' => 'cash', 'given_on' => today()->toDateString()]);

    $treasurer = staffWith($owner, 'finance_officer', $lamashegu, 'treasurer@example.test');
    $this->actingAs($treasurer)->getJson('/api/pledges')->assertOk()->assertJsonPath('rows.0.given_minor', 25000)->assertJsonPath('rows.0.amount_minor', 100000);
    $this->actingAs($treasurer)->getJson('/api/giving')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('sum_minor', 25000);
    expect(fn () => $giving->record($treasurer, $bolga, ['fund_id' => $fund('Offering')->id, 'amount_minor' => 100, 'method' => 'cash',
        'given_on' => today()->toDateString()]))->toThrow(GivingException::class, 'may not record');
});
