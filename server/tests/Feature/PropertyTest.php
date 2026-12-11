<?php

use App\Domain\Church\Departments;
use App\Domain\Inventory\Property;
use App\Domain\Members\Members;
use App\Domain\Staff\StaffService;
use App\Models\Asset;
use App\Models\AssetEvent;
use App\Security\RoleCatalog;
use App\Security\Scope;

// Part 9a: the property register (paid extra). Items, who keeps them, loans out and back, repairs and letting go.

function propertyChurch(array $features = ['inventory']): array
{
    [$church, $owner, $district, $lamashegu, $bolga] = churchWithAssemblies(['features' => $features]);

    return compact('church', 'owner', 'district', 'lamashegu', 'bolga');
}

it('stays shut unless the licence names inventory', function () {
    ['owner' => $owner, 'lamashegu' => $lamashegu] = propertyChurch(['projects']);
    expect(collect(RoleCatalog::built())->keys())->not->toContain('inventory.view');
    $this->actingAs($owner)->getJson('/api/property')->assertOk()->assertJsonPath('total', 0)->assertJsonPath('can_add', false);
    $this->actingAs($owner)->postJson('/api/property', ['unit_id' => $lamashegu->id, 'name' => 'Keyboard', 'kind' => 'instrument'])->assertStatus(422);
    $menu = collect($this->actingAs($owner)->getJson('/api/shell')->json('menu.tabs'))->pluck('label');
    expect($menu)->not->toContain('Property');
});

it('keeps items with their keeper, lends them out and back, repairs them and lets them go, writing the history', function () {
    ['owner' => $owner, 'lamashegu' => $lamashegu, 'bolga' => $bolga] = propertyChurch();
    $elder = staffWith($owner, 'elder', $lamashegu, 'elder@zoe.test');
    $bolgaPastor = staffWith($owner, 'pastor', $bolga, 'bolga@zoe.test');
    $ama = app(Members::class)->add($owner, $lamashegu, ['first_name' => 'Ama', 'last_name' => 'Mensah'], stage('member'));

    $r = $this->actingAs($owner)->postJson('/api/property', ['unit_id' => $lamashegu->id, 'name' => 'Yamaha keyboard', 'kind' => 'instrument', 'serial_no' => 'YK-123',
        'location' => 'Main hall', 'keeper_id' => $elder->id, 'bought_on' => '2025-06-01', 'cost_minor' => 850000, 'supplier' => 'Melcom'])
        ->assertCreated()->assertJsonPath('number', 'GCI-AS000001');
    $keyboard = Asset::query()->findOrFail($r->json('id'));
    $this->actingAs($owner)->postJson('/api/property', ['unit_id' => $lamashegu->id, 'name' => 'Plastic chairs (50)', 'kind' => 'furniture', 'cost_minor' => 150000])->assertCreated();
    $this->actingAs($owner)->postJson('/api/property', ['unit_id' => $lamashegu->id, 'name' => 'Bad', 'kind' => 'rocket'])->assertStatus(422);

    $this->actingAs($owner)->getJson('/api/property')->assertJsonPath('total', 2)->assertJsonPath('value_minor', 1000000);
    $this->actingAs($owner)->getJson('/api/property?q=YK-123')->assertJsonPath('total', 1);

    // The keeper sees only what they keep, and can say what condition it is in, but not lend it.
    $this->actingAs($elder)->getJson('/api/property')->assertJsonPath('total', 1)->assertJsonPath('rows.0.keeper.name', 'Elder');
    $this->actingAs($elder)->getJson("/api/property/{$keyboard->id}")->assertJsonPath('can', ['manage' => false, 'report' => true]);
    $this->actingAs($elder)->postJson("/api/property/{$keyboard->id}/condition", ['condition' => 'fair', 'note' => 'Two keys stick'])->assertOk();
    $this->actingAs($elder)->postJson("/api/property/{$keyboard->id}/lend", ['member_id' => $ama->id])->assertStatus(422);
    $menu = collect($this->actingAs($elder)->getJson('/api/shell')->json('menu.tabs'))->firstWhere('label', 'Property');
    expect(collect($menu['sections'][0]['groups'][0]['items'])->pluck('label')->all())->toBe(['Property register']);
    // Another assembly's pastor does not see it.
    $this->actingAs($bolgaPastor)->getJson("/api/property/{$keyboard->id}")->assertNotFound();

    // Lent to a member for a week; it cannot be lent twice, repaired or let go while out.
    $this->actingAs($owner)->postJson("/api/property/{$keyboard->id}/lend", [])->assertStatus(422)->assertJsonPath('message', 'Say who is borrowing it.');
    $this->actingAs($owner)->postJson("/api/property/{$keyboard->id}/lend", ['member_id' => $ama->id, 'out_on' => today()->subDays(10)->toDateString(),
        'due_on' => today()->subDays(3)->toDateString(), 'phone' => '0244000000'])->assertCreated();
    $this->actingAs($owner)->postJson("/api/property/{$keyboard->id}/lend", ['borrower_name' => 'Someone'])->assertStatus(422)->assertJsonPath('message', 'It is already lent out.');
    $this->actingAs($owner)->postJson("/api/property/{$keyboard->id}/repair", [])->assertStatus(422);
    $this->actingAs($owner)->postJson("/api/property/{$keyboard->id}/dispose", ['how' => 'stolen', 'reason' => 'Gone'])->assertStatus(422);
    $this->actingAs($owner)->getJson('/api/property')->assertJsonPath('rows.1.loan', ['borrower' => 'Ama Mensah', 'due_on' => today()->subDays(3)->toDateString(), 'late' => true]);
    $this->actingAs($owner)->getJson("/api/property/{$keyboard->id}")->assertJsonPath('loan.borrower', 'Ama Mensah')->assertJsonPath('loan.late', true);
    $this->actingAs($owner)->getJson('/api/property/loans?status=late')->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.asset.number', 'GCI-AS000001');
    $this->actingAs($owner)->getJson('/api/portal')->assertJsonFragment(['label' => 'Property lent out past the day it was due back', 'count' => 1]);

    $this->actingAs($owner)->postJson("/api/property/{$keyboard->id}/back", ['condition' => 'poor', 'note' => 'Stand missing'])->assertOk();
    $this->actingAs($owner)->getJson('/api/property/loans')->assertJsonCount(0, 'rows');
    $this->actingAs($owner)->getJson('/api/property/loans?status=all')->assertJsonPath('rows.0.returned_condition', 'poor');

    $this->actingAs($owner)->postJson("/api/property/{$keyboard->id}/repair", ['note' => 'Keys and stand'])->assertOk();
    $this->actingAs($owner)->postJson("/api/property/{$keyboard->id}/repaired", ['condition' => 'good'])->assertOk();
    $this->actingAs($owner)->postJson("/api/property/{$keyboard->id}/dispose", ['how' => 'sold', 'reason' => 'Replaced with a new one'])->assertStatus(422)
        ->assertJsonPath('message', 'Give what it was sold for.');
    $this->actingAs($owner)->postJson("/api/property/{$keyboard->id}/dispose", ['how' => 'sold', 'reason' => 'Replaced with a new one', 'amount_minor' => 300000])->assertOk();

    // Let go: off the usual list, kept on the register as it was.
    $this->actingAs($owner)->getJson('/api/property')->assertJsonPath('total', 1);
    $this->actingAs($owner)->getJson('/api/property?status=disposed')->assertJsonPath('rows.0.status', 'disposed');
    $this->actingAs($owner)->patchJson("/api/property/{$keyboard->id}", ['name' => 'Renamed', 'kind' => 'instrument'])->assertStatus(422);
    $show = $this->actingAs($owner)->getJson("/api/property/{$keyboard->id}")->assertOk();
    expect($show->json('disposed_for_minor'))->toBe(300000)
        ->and(collect($show->json('history'))->pluck('what')->reverse()->values()->all())->toBe(['added', 'condition', 'lent', 'returned', 'repair', 'repaired', 'disposed'])
        ->and(AssetEvent::query()->where('asset_id', $keyboard->id)->where('what', 'condition')->value('note'))->toBe('Fair: Two keys stick');

    // A change of keeper is written down.
    $chairs = Asset::query()->where('name', 'like', 'Plastic%')->firstOrFail();
    $this->actingAs($owner)->patchJson("/api/property/{$chairs->id}", ['name' => 'Plastic chairs (50)', 'kind' => 'furniture', 'cost_minor' => 150000, 'keeper_id' => $elder->id])->assertOk();
    expect(AssetEvent::query()->where('asset_id', $chairs->id)->where('what', 'kept_by')->value('note'))->toBe('Now kept by Elder.');

    $csv = $this->actingAs($owner)->get('/api/export/property?format=csv&status=all')->assertOk()->getContent();
    expect($csv)->toContain('GCI-AS000001')->toContain('Plastic chairs (50)');
    expect($this->actingAs($owner)->get('/api/export/lent?format=csv&status=all')->assertOk()->getContent())->toContain('Ama Mensah');
});

it('keeps a department\'s items to that department', function () {
    ['owner' => $owner, 'district' => $district, 'lamashegu' => $lamashegu] = propertyChurch();
    $music = app(Departments::class)->add($owner, 'Music');
    $youth = app(Departments::class)->add($owner, 'Youth');
    $musicHead = app(StaffService::class)->add($owner, 'Music Head', 'music@zoe.test', 'Music-password-1', 'department_head', Scope::department($district, $music));
    $youthHead = app(StaffService::class)->add($owner, 'Youth Head', 'youth@zoe.test', 'Youth-password-1', 'department_head', Scope::department($district, $youth));

    $this->actingAs($musicHead)->postJson('/api/property', ['unit_id' => $lamashegu->id, 'department_id' => $youth->id, 'name' => 'Football', 'kind' => 'other'])->assertStatus(422);
    $drums = $this->actingAs($musicHead)->postJson('/api/property', ['unit_id' => $lamashegu->id, 'department_id' => $music->id, 'name' => 'Drum set', 'kind' => 'instrument'])
        ->assertCreated()->json('id');
    $this->actingAs($owner)->postJson('/api/property', ['unit_id' => $lamashegu->id, 'name' => 'Pulpit', 'kind' => 'furniture'])->assertCreated();

    $this->actingAs($musicHead)->getJson('/api/property')->assertJsonPath('total', 1)->assertJsonPath('rows.0.department.name', 'Music');
    $this->actingAs($youthHead)->getJson('/api/property')->assertJsonPath('total', 0);
    $this->actingAs($youthHead)->getJson("/api/property/{$drums}")->assertNotFound();
    $this->actingAs($owner)->getJson('/api/property')->assertJsonPath('total', 2);
    expect(app(Property::class)->placesToAdd($youthHead))->not->toBeEmpty();
});
