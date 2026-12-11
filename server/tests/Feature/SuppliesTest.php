<?php

use App\Domain\Church\Departments;
use App\Domain\Staff\StaffService;
use App\Models\SupplyMove;
use App\Security\Scope;

// Part 9b: supplies and their stock (paid extra). Stock is the sum of moves that are never changed.

it('stays shut unless the licence names inventory', function () {
    [, $owner, , $lamashegu] = churchWithAssemblies(['features' => ['projects']]);
    $this->actingAs($owner)->getJson('/api/supplies')->assertOk()->assertJsonCount(0, 'rows')->assertJsonPath('can_add', false);
    $this->actingAs($owner)->postJson('/api/supplies', ['unit_id' => $lamashegu->id, 'name' => 'Cups', 'measure' => 'packs'])->assertStatus(422);
});

it('keeps stock as moves: received, used, counted and reversed, never below nothing', function () {
    [, $owner, , $lamashegu, $bolga] = churchWithAssemblies(['features' => ['inventory']]);
    $secretary = staffWith($owner, 'secretary', $lamashegu, 'sec@zoe.test');
    $bolgaPastor = staffWith($owner, 'pastor', $bolga, 'bolga@zoe.test');

    $cups = $this->actingAs($owner)->postJson('/api/supplies', ['unit_id' => $lamashegu->id, 'name' => 'Communion cups', 'measure' => 'packs', 'low_at' => 5,
        'location' => 'Vestry'])->assertCreated()->json('id');
    $this->actingAs($owner)->postJson('/api/supplies', ['unit_id' => $lamashegu->id, 'name' => 'communion CUPS', 'measure' => 'packs'])->assertStatus(422);
    $this->actingAs($owner)->postJson('/api/supplies', ['unit_id' => $bolga->id, 'name' => 'Communion cups', 'measure' => 'packs'])->assertCreated(); // another place may

    $move = fn (array $d) => $this->actingAs($owner)->postJson("/api/supplies/{$cups}/moves", $d);
    $move(['kind' => 'received', 'quantity' => 12, 'cost_minor' => 24000, 'party' => 'Melcom', 'reference' => 'INV-55'])->assertCreated()->assertJsonPath('quantity', 12);
    $move(['kind' => 'used', 'quantity' => 4, 'party' => 'First Sunday communion'])->assertCreated()->assertJsonPath('quantity', -4);
    $move(['kind' => 'used', 'quantity' => 9])->assertStatus(422)->assertJsonPath('message', 'Only 8 packs left.');
    $move(['kind' => 'used', 'quantity' => 0])->assertStatus(422);
    $move(['kind' => 'received', 'quantity' => 2, 'on' => today()->addDay()->toDateString()])->assertStatus(422);
    // A count finds 6 on the shelf: the move is the difference.
    $move(['kind' => 'counted', 'quantity' => 6, 'note' => 'Two packs damaged by water'])->assertCreated()->assertJsonPath('quantity', -2);
    $move(['kind' => 'counted', 'quantity' => 6])->assertCreated()->assertJsonPath('quantity', 0);

    $this->actingAs($owner)->getJson("/api/supplies/{$cups}")->assertJsonPath('on_hand', 6)->assertJsonPath('low', false);
    // Undo the delivery? Not while some of it has been used.
    $delivery = SupplyMove::query()->where('kind', 'received')->firstOrFail();
    $this->actingAs($owner)->postJson("/api/supply-moves/{$delivery->id}/reverse", ['reason' => 'Wrong supply'])->assertStatus(422);
    // Undo the use instead: the stock goes back up, the first move stays as it was.
    $used = SupplyMove::query()->where('kind', 'used')->firstOrFail();
    $this->actingAs($owner)->postJson("/api/supply-moves/{$used->id}/reverse", ['reason' => 'Entered on the wrong supply'])->assertOk();
    $this->actingAs($owner)->postJson("/api/supply-moves/{$used->id}/reverse", ['reason' => 'Again'])->assertStatus(422);
    expect($used->fresh()->quantity)->toBe(-4);
    expect(collect($this->actingAs($owner)->getJson("/api/supplies/{$cups}")->json('moves'))->firstWhere('id', $used->id)['reversed'])->toBeTrue();
    $this->actingAs($owner)->getJson("/api/supplies/{$cups}")->assertJsonPath('on_hand', 10);

    $move(['kind' => 'used', 'quantity' => 6])->assertCreated();
    $show = $this->actingAs($owner)->getJson("/api/supplies/{$cups}")->assertJsonPath('on_hand', 4)->assertJsonPath('low', true);
    expect(collect($show->json('moves'))->pluck('kind')->all())->toBe(['used', 'reversal', 'counted', 'counted', 'used', 'received']);

    // Running low: on the list's filter and the to-do list.
    $this->actingAs($owner)->getJson('/api/supplies?low=1')->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.name', 'Communion cups');
    $this->actingAs($owner)->getJson('/api/portal')->assertJsonFragment(['label' => 'Supplies running low', 'count' => 1]);

    // The secretary sees it (inventory.view) but records nothing; another assembly's pastor does not see it.
    $this->actingAs($secretary)->getJson('/api/supplies?low=1')->assertJsonCount(1, 'rows');
    $this->actingAs($secretary)->getJson("/api/supplies/{$cups}")->assertJsonPath('can.manage', false);
    $this->actingAs($secretary)->postJson("/api/supplies/{$cups}/moves", ['kind' => 'used', 'quantity' => 1])->assertStatus(422);
    $this->actingAs($bolgaPastor)->getJson("/api/supplies/{$cups}")->assertNotFound();

    // No longer kept: off the list, no more moves, its history stays.
    $this->actingAs($owner)->patchJson("/api/supplies/{$cups}", ['name' => 'Communion cups', 'measure' => 'packs', 'is_active' => false])->assertOk();
    $this->actingAs($owner)->getJson('/api/supplies')->assertJsonCount(1, 'rows');
    $move(['kind' => 'received', 'quantity' => 1])->assertStatus(422);

    $csv = $this->actingAs($owner)->get('/api/export/stockmoves?format=csv')->assertOk()->getContent();
    expect($csv)->toContain('Two packs damaged by water')->toContain('Melcom');
    expect($this->actingAs($owner)->get('/api/export/supplies?format=csv')->assertOk()->getContent())->toContain('Communion cups');
});

it('keeps a department\'s supplies to that department', function () {
    [, $owner, $district, $lamashegu] = churchWithAssemblies(['features' => ['inventory']]);
    $choir = app(Departments::class)->add($owner, 'Choir');
    $youth = app(Departments::class)->add($owner, 'Youth');
    $choirHead = app(StaffService::class)->add($owner, 'Choir Head', 'choir@zoe.test', 'Choir-password-1', 'department_head', Scope::department($district, $choir));
    $youthHead = app(StaffService::class)->add($owner, 'Youth Head', 'youth@zoe.test', 'Youth-password-1', 'department_head', Scope::department($district, $youth));

    $robes = $this->actingAs($choirHead)->postJson('/api/supplies', ['unit_id' => $lamashegu->id, 'department_id' => $choir->id, 'name' => 'Robe hangers', 'measure' => 'pieces'])
        ->assertCreated()->json('id');
    $this->actingAs($choirHead)->postJson("/api/supplies/{$robes}/moves", ['kind' => 'received', 'quantity' => 30])->assertCreated();
    $this->actingAs($youthHead)->getJson('/api/supplies')->assertJsonCount(0, 'rows');
    $this->actingAs($youthHead)->postJson("/api/supplies/{$robes}/moves", ['kind' => 'used', 'quantity' => 1])->assertNotFound();
    $this->actingAs($owner)->getJson('/api/supplies')->assertJsonPath('rows.0.on_hand', 30);
});
