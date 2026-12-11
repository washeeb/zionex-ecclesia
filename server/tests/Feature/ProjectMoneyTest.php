<?php

use App\Domain\Payments\OnlinePayments;
use App\Domain\Projects\Projects;
use App\Models\FinanceEntry;
use App\Models\Gift;
use App\Models\OnlinePayment;
use App\Models\Project;
use Illuminate\Support\Facades\Http;

// Part 8b: money for a project. Gifts towards it and cash book entries for it, against its budget.

/** A church with giving, the cash book and projects, and a roof project at Lamashegu with a budget. */
function projectMoneyChurch(array $features = ['giving', 'projects']): array
{
    $f = financeChurch($features);
    $f['finance']->saveSettings($f['owner'], ['approval_over_minor' => 100000]); // expenses over 1,000.00 wait for approval
    $details = ['name' => 'New chapel roof', 'kind' => 'building', 'budget_minor' => 4500000];
    // Without projects in the licence nobody can start one; a project left from an earlier licence is made directly.
    $roof = in_array('projects', $features, true) ? app(Projects::class)->start($f['owner'], $f['lamashegu'], $details)
        : Project::query()->create($details + ['church_id' => $f['church']->id, 'unit_id' => $f['lamashegu']->id, 'currency' => 'GHS', 'status' => 'active', 'created_by' => $f['owner']->id]);

    return $f + compact('roof');
}

it('records gifts and cash book entries for a project and shows them against its budget', function () {
    ['owner' => $owner, 'lamashegu' => $lamashegu, 'bolga' => $bolga, 'district' => $district, 'fund' => $fund, 'ama' => $ama, 'cash' => $cash, 'cat' => $cat, 'roof' => $roof]
        = projectMoneyChurch();
    $building = $fund('Building fund');

    // The forms offer open projects of the place and those above it, never those of another assembly.
    $districtHall = app(Projects::class)->start($owner, $district, ['name' => 'District hall', 'kind' => 'building']);
    $bolgaWell = app(Projects::class)->start($owner, $bolga, ['name' => 'Borehole', 'kind' => 'outreach']);
    expect(collect($this->actingAs($owner)->getJson("/api/projects/towards?unit_id={$lamashegu->id}")->assertOk()->json('data'))->pluck('name')->all())
        ->toBe(['District hall', 'New chapel roof']);

    $gift = $this->actingAs($owner)->postJson('/api/giving', ['unit_id' => $lamashegu->id, 'member_id' => $ama->id, 'fund_id' => $building->id, 'amount_minor' => 50000,
        'method' => 'cash', 'given_on' => today()->toDateString(), 'project_id' => $roof->id])->assertCreated();
    $this->actingAs($owner)->postJson('/api/giving', ['unit_id' => $lamashegu->id, 'fund_id' => $building->id, 'amount_minor' => 20000, 'method' => 'cash',
        'given_on' => today()->toDateString(), 'project_id' => $roof->id])->assertCreated();
    $this->actingAs($owner)->postJson('/api/giving', ['unit_id' => $lamashegu->id, 'fund_id' => $building->id, 'amount_minor' => 100, 'method' => 'cash',
        'given_on' => today()->toDateString(), 'project_id' => $bolgaWell->id])->assertStatus(422)->assertJsonPath('message', 'Borehole is not a project of Lamashegu Assembly or a place above it.');
    // A mistake undone: the reversal comes off the project's total too.
    $this->actingAs($owner)->postJson("/api/giving/{$gift->json('id')}/reverse", ['reason' => 'Entered twice'])->assertOk();
    $this->actingAs($owner)->postJson('/api/giving', ['unit_id' => $lamashegu->id, 'member_id' => $ama->id, 'fund_id' => $building->id, 'amount_minor' => 50000,
        'method' => 'cash', 'given_on' => today()->toDateString(), 'project_id' => $roof->id])->assertCreated();

    // Spending: under the approval limit it is posted; over it, it waits and is shown apart.
    $this->actingAs($owner)->postJson('/api/finance/entries', ['money_account_id' => $cash->id, 'kind' => 'income', 'category_id' => $cat('Donations and gifts')->id,
        'amount_minor' => 60000, 'on' => today()->toDateString(), 'project_id' => $roof->id])->assertCreated();
    $this->actingAs($owner)->postJson('/api/finance/entries', ['money_account_id' => $cash->id, 'kind' => 'expense', 'category_id' => $cat('Building and repairs')->id,
        'amount_minor' => 40000, 'on' => today()->toDateString(), 'party' => 'Roofing sheets', 'project_id' => $roof->id])->assertCreated()->assertJsonPath('status', 'posted');
    $this->actingAs($owner)->postJson('/api/finance/entries', ['money_account_id' => $cash->id, 'kind' => 'expense', 'category_id' => $cat('Building and repairs')->id,
        'amount_minor' => 200000, 'on' => today()->toDateString(), 'party' => 'Carpenter', 'project_id' => $roof->id])->assertCreated()->assertJsonPath('status', 'waiting');
    $this->actingAs($owner)->postJson('/api/finance/entries', ['money_account_id' => $cash->id, 'kind' => 'giving', 'amount_minor' => 1000, 'on' => today()->toDateString(),
        'project_id' => $roof->id])->assertStatus(422);
    // Reversing an entry keeps it on the project, so the two cancel out there.
    $wrong = FinanceEntry::query()->findOrFail($this->actingAs($owner)->postJson('/api/finance/entries', ['money_account_id' => $cash->id, 'kind' => 'expense',
        'category_id' => $cat('Transport')->id, 'amount_minor' => 5000, 'on' => today()->toDateString(), 'project_id' => $roof->id])->assertCreated()->json('id'));
    $this->actingAs($owner)->postJson("/api/finance/entries/{$wrong->id}/reverse", ['reason' => 'Not for the roof'])->assertOk();
    expect(FinanceEntry::query()->where('reverses_id', $wrong->id)->value('project_id'))->toBe($roof->id);

    $this->actingAs($owner)->getJson("/api/projects/{$roof->id}")->assertOk()
        ->assertJsonPath('money', ['given_minor' => 70000, 'income_minor' => 60000, 'spent_minor' => 40000, 'waiting_minor' => 200000]);
    $this->actingAs($owner)->getJson("/api/giving?project_id={$roof->id}")->assertJsonPath('total', 4)->assertJsonPath('rows.0.project.number', 'GCI-PJ000001');
    $this->actingAs($owner)->getJson("/api/finance/entries?project_id={$roof->id}")->assertJsonPath('rows.0.project.name', 'New chapel roof');

    // A done project takes no more money.
    $this->actingAs($owner)->postJson("/api/projects/{$roof->id}/status", ['status' => 'done'])->assertOk();
    $this->actingAs($owner)->postJson('/api/giving', ['unit_id' => $lamashegu->id, 'fund_id' => $building->id, 'amount_minor' => 100, 'method' => 'cash',
        'given_on' => today()->toDateString(), 'project_id' => $roof->id])->assertStatus(422)->assertJsonPath('message', 'Choose an open project.');

    // The lead sees the money without seeing giving; someone given only a task does not.
    $elder = staffWith($owner, 'elder', $lamashegu, 'elder@zoe.test');
    $roof->forceFill(['lead_id' => $elder->id])->save();
    $this->actingAs($elder)->getJson("/api/projects/{$roof->id}")->assertJsonPath('money.given_minor', 70000)->assertJsonPath('money_lists', ['gifts' => false, 'entries' => false]);
    $this->actingAs($owner)->getJson("/api/projects/{$roof->id}")->assertJsonPath('money_lists', ['gifts' => true, 'entries' => true]);
});

it('keeps project money shut without both giving and projects in the licence', function () {
    ['owner' => $owner, 'lamashegu' => $lamashegu, 'fund' => $fund, 'roof' => $roof] = projectMoneyChurch(['giving']);
    $this->actingAs($owner)->getJson("/api/projects/towards?unit_id={$lamashegu->id}")->assertOk()->assertJsonCount(0, 'data');
    $this->actingAs($owner)->postJson('/api/giving', ['unit_id' => $lamashegu->id, 'fund_id' => $fund('Building fund')->id, 'amount_minor' => 100, 'method' => 'cash',
        'given_on' => today()->toDateString(), 'project_id' => $roof->id])->assertStatus(422);
    expect(Gift::query()->count())->toBe(0);
});

it('offers a project on the public giving page only when the church marks it, and records the online gift towards it', function () {
    ['owner' => $owner, 'lamashegu' => $lamashegu, 'fund' => $fund, 'roof' => $roof] = projectMoneyChurch();
    app(OnlinePayments::class)->saveSettings($owner, ['provider' => 'paystack', 'keys' => ['secret_key' => 'sk_test_secret1'], 'giving_open' => true, 'events_open' => false]);
    $building = $fund('Building fund');
    Http::fake([
        'api.paystack.co/transaction/initialize' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/abc', 'access_code' => 'abc']]),
        'api.paystack.co/transaction/verify/*' => Http::response(['status' => true, 'data' => ['status' => 'success', 'amount' => 25000, 'currency' => 'GHS', 'id' => 7, 'channel' => 'card']]),
    ]);
    $form = ['fund_id' => $building->id, 'unit_id' => $lamashegu->id, 'amount' => '250', 'name' => 'Kofi', 'email' => 'kofi@example.test', 'project_id' => $roof->id];

    $this->get('/give')->assertOk()->assertDontSee('New chapel roof');
    $this->post('/give', $form)->assertRedirect()->assertSessionHas('pay_error', 'Choose a project from the list.');

    $this->actingAs($owner)->patchJson("/api/projects/{$roof->id}", ['unit_id' => $lamashegu->id, 'name' => 'New chapel roof', 'kind' => 'building',
        'budget_minor' => 4500000, 'give_online' => true])->assertOk();
    auth()->logout();
    $this->get('/give')->assertOk()->assertSee('New chapel roof (Lamashegu Assembly)');
    $this->post('/give', $form)->assertRedirect('https://checkout.paystack.com/abc');
    $p = OnlinePayment::query()->sole();
    expect($p->project_id)->toBe($roof->id);
    $this->get("/give/done?ref={$p->reference}")->assertOk()->assertSee('Thank you');
    expect(Gift::query()->sole()->project_id)->toBe($roof->id)
        ->and(Project::query()->find($roof->id)->give_online)->toBeTrue();
});
