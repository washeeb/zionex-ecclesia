<?php

use App\Domain\Inventory\Supplies;
use App\Models\Asset;
use App\Models\FinanceEntry;
use App\Models\FinanceSetting;
use App\Models\SupplyMove;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

// Part 9: what stock is worth, supplies sent between places, property moved, book value, photos, and the links
// to the church accounts.

it('values stock at average cost, with nothing stranded by rounding', function () {
    expect(Supplies::valueOf(-1, 3, 1000))->toBe(-333)
        ->and(Supplies::valueOf(-3, 3, 1000))->toBe(-1000) // the last of it takes all that is left
        ->and(Supplies::valueOf(2, 3, 1000))->toBe(667) // a gift comes in at the average
        ->and(Supplies::valueOf(5, 0, 0))->toBe(0);

    [, $owner, , $lamashegu] = churchWithAssemblies(['features' => ['inventory']]);
    $cups = $this->actingAs($owner)->postJson('/api/supplies', ['unit_id' => $lamashegu->id, 'name' => 'Cups', 'measure' => 'packs'])->json('id');
    $move = fn (array $d) => $this->actingAs($owner)->postJson("/api/supplies/{$cups}/moves", $d)->assertCreated();
    $move(['kind' => 'received', 'quantity' => 10, 'cost_minor' => 10000]); // 10.00 a pack
    $move(['kind' => 'received', 'quantity' => 10, 'cost_minor' => 30000]); // 30.00 a pack: average 20.00
    $move(['kind' => 'used', 'quantity' => 5])->assertJsonPath('value_minor', -10000);
    $move(['kind' => 'received', 'quantity' => 1]); // a gift, at the average
    $this->actingAs($owner)->getJson("/api/supplies/{$cups}")->assertJsonPath('on_hand', 16)->assertJsonPath('value_minor', 32000)->assertJsonPath('unit_cost_minor', 2000);
    $move(['kind' => 'used', 'quantity' => 16])->assertJsonPath('value_minor', -32000);
    $this->actingAs($owner)->getJson('/api/supplies')->assertJsonPath('rows.0.value_minor', 0)->assertJsonPath('value_minor', 0);
});

it('sends supplies to another place as two moves that pair, undone together', function () {
    [, $owner, , $lamashegu, $bolga] = churchWithAssemblies(['features' => ['inventory']]);
    $lamPastor = staffWith($owner, 'pastor', $lamashegu, 'lam@zoe.test');
    $cups = $this->actingAs($owner)->postJson('/api/supplies', ['unit_id' => $lamashegu->id, 'name' => 'Communion cups', 'measure' => 'packs'])->json('id');
    $this->actingAs($owner)->postJson("/api/supplies/{$cups}/moves", ['kind' => 'received', 'quantity' => 10, 'cost_minor' => 20000])->assertCreated();

    // Only someone who looks after supplies at both places may send.
    $this->actingAs($lamPastor)->postJson("/api/supplies/{$cups}/send", ['unit_id' => $bolga->id, 'quantity' => 4])->assertStatus(422);
    $this->actingAs($owner)->postJson("/api/supplies/{$cups}/send", ['unit_id' => $bolga->id, 'quantity' => 11])->assertStatus(422)->assertJsonPath('message', 'Only 10 packs left.');
    $this->actingAs($owner)->postJson("/api/supplies/{$cups}/send", ['unit_id' => $lamashegu->id, 'quantity' => 1])->assertStatus(422);
    $this->actingAs($owner)->postJson("/api/supplies/{$cups}/send", ['unit_id' => $bolga->id, 'quantity' => 4, 'note' => 'For the harvest'])->assertCreated();

    $there = $this->actingAs($owner)->getJson('/api/supplies?unit_id='.$bolga->id)->assertJsonCount(1, 'rows')->json('rows.0');
    expect($there['name'])->toBe('Communion cups')->and($there['on_hand'])->toBe(4)->and($there['value_minor'])->toBe(8000);
    $this->actingAs($owner)->getJson("/api/supplies/{$cups}")->assertJsonPath('on_hand', 6)->assertJsonPath('value_minor', 12000)
        ->assertJsonPath('moves.0.kind', 'sent')->assertJsonPath('moves.0.party', 'Bolgatanga Assembly')->assertJsonPath('moves.0.paired', true);

    // A second sending goes on the same supply there; one counted in another measure is refused.
    $this->actingAs($owner)->postJson("/api/supplies/{$cups}/send", ['unit_id' => $bolga->id, 'quantity' => 1])->assertCreated();
    $this->actingAs($owner)->getJson('/api/supplies?unit_id='.$bolga->id)->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.on_hand', 5);
    $water = $this->actingAs($owner)->postJson('/api/supplies', ['unit_id' => $lamashegu->id, 'name' => 'Water', 'measure' => 'sachets'])->json('id');
    $this->actingAs($owner)->postJson('/api/supplies', ['unit_id' => $bolga->id, 'name' => 'Water', 'measure' => 'bottles'])->assertCreated();
    $this->actingAs($owner)->postJson("/api/supplies/{$water}/moves", ['kind' => 'received', 'quantity' => 50])->assertCreated();
    $this->actingAs($owner)->postJson("/api/supplies/{$water}/send", ['unit_id' => $bolga->id, 'quantity' => 5])->assertStatus(422)
        ->assertJsonPath('message', 'Bolgatanga Assembly counts Water in bottles, not sachets.');

    // Undo the first sending: both sides go back.
    $sent = SupplyMove::query()->where('kind', 'sent')->where('quantity', -4)->firstOrFail();
    $this->actingAs($owner)->postJson("/api/supply-moves/{$sent->id}/reverse", ['reason' => 'Sent to the wrong assembly'])->assertOk();
    $this->actingAs($owner)->getJson("/api/supplies/{$cups}")->assertJsonPath('on_hand', 9);
    $this->actingAs($owner)->getJson('/api/supplies?unit_id='.$bolga->id)->assertJsonPath('rows.0.on_hand', 1);
    expect(SupplyMove::query()->where('kind', 'reversal')->count())->toBe(2);

    // Once the other place has used what arrived, the sending cannot be undone.
    $this->actingAs($owner)->postJson("/api/supplies/{$there['id']}/moves", ['kind' => 'used', 'quantity' => 1])->assertCreated();
    $second = SupplyMove::query()->where('kind', 'sent')->where('quantity', -1)->firstOrFail();
    $this->actingAs($owner)->postJson("/api/supply-moves/{$second->id}/reverse", ['reason' => 'Not needed'])->assertStatus(422);
});

it('records a delivery as an expense, and undoes it with the delivery', function () {
    $f = financeChurch(['giving', 'inventory']);
    ['owner' => $owner, 'lamashegu' => $lamashegu, 'cat' => $cat, 'bank' => $bank, 'cash' => $cash] = $f;
    FinanceSetting::query()->updateOrCreate(['church_id' => $owner->church_id], ['approval_over_minor' => 100000]); // up to 1,000.00 posts at once
    $cups = $this->actingAs($owner)->postJson('/api/supplies', ['unit_id' => $lamashegu->id, 'name' => 'Communion cups', 'measure' => 'packs'])->json('id');
    $this->actingAs($owner)->getJson("/api/supplies/{$cups}")->assertJsonPath('money.accounts.0.name', 'Cash box');

    $move = fn (array $d) => $this->actingAs($owner)->postJson("/api/supplies/{$cups}/moves", $d);
    $music = $cat('Office and printing')->id;
    // Not without a cost; the cash box cannot pay what it does not hold.
    $move(['kind' => 'received', 'quantity' => 12, 'money_account_id' => $bank->id, 'category_id' => $music])->assertStatus(422);
    $move(['kind' => 'received', 'quantity' => 12, 'cost_minor' => 24000, 'money_account_id' => $cash->id, 'category_id' => $music])->assertStatus(422);
    expect(SupplyMove::query()->count())->toBe(0); // refused there, nothing kept here either

    $move(['kind' => 'received', 'quantity' => 12, 'cost_minor' => 24000, 'party' => 'Melcom', 'reference' => 'INV-55', 'money_account_id' => $bank->id,
        'category_id' => $music])->assertCreated();
    $entry = FinanceEntry::query()->where('kind', 'expense')->sole();
    expect($entry->amount_minor)->toBe(-24000)->and($entry->status)->toBe('posted')->and($entry->party)->toBe('Melcom')
        ->and($entry->note)->toBe('Supplies: 12 packs of Communion cups');
    $this->actingAs($owner)->getJson("/api/supplies/{$cups}")->assertJsonPath('moves.0.in_accounts', true);

    $delivery = SupplyMove::query()->where('kind', 'received')->sole();
    $this->actingAs($owner)->postJson("/api/supply-moves/{$delivery->id}/reverse", ['reason' => 'Returned to the shop'])->assertOk();
    expect(FinanceEntry::query()->where('reverses_id', $entry->id)->sole()->amount_minor)->toBe(24000);

    // An expense still waiting for approval must be turned down in the accounts first.
    FinanceSetting::query()->updateOrCreate(['church_id' => $owner->church_id], ['approval_over_minor' => 0]);
    $move(['kind' => 'received', 'quantity' => 5, 'cost_minor' => 9000, 'money_account_id' => $bank->id, 'category_id' => $music])->assertCreated();
    expect(FinanceEntry::query()->where('status', 'waiting')->count())->toBe(1);
    $waiting = SupplyMove::query()->where('kind', 'received')->where('quantity', 5)->sole();
    $this->actingAs($owner)->postJson("/api/supply-moves/{$waiting->id}/reverse", ['reason' => 'Wrong'])->assertStatus(422)
        ->assertJsonPath('message', 'Its entry in the accounts is waiting for approval: have it turned down there first.');
});

it('keeps the accounts link shut without the church accounts in the licence', function () {
    [, $owner, , $lamashegu] = churchWithAssemblies(['features' => ['inventory']]);
    $cups = $this->actingAs($owner)->postJson('/api/supplies', ['unit_id' => $lamashegu->id, 'name' => 'Cups', 'measure' => 'packs'])->json('id');
    $this->actingAs($owner)->getJson("/api/supplies/{$cups}")->assertJsonPath('money', null);
    $this->actingAs($owner)->postJson("/api/supplies/{$cups}/moves", ['kind' => 'received', 'quantity' => 1, 'cost_minor' => 100,
        'money_account_id' => (string) Str::uuid7(), 'category_id' => (string) Str::uuid7()])->assertStatus(422);
});

it('moves property between places, writes down its value, keeps a photo, and links buying and selling to the accounts', function () {
    Storage::fake('local');
    $f = financeChurch(['giving', 'inventory']);
    ['owner' => $owner, 'lamashegu' => $lamashegu, 'bolga' => $bolga, 'cat' => $cat, 'bank' => $bank] = $f;
    FinanceSetting::query()->updateOrCreate(['church_id' => $owner->church_id], ['approval_over_minor' => 10_000_000]);
    $lamPastor = staffWith($owner, 'pastor', $lamashegu, 'lam@zoe.test');

    // Bought four years ago for 10,000.00, a working life of 8 years: about half its cost now. Before the bank's
    // records begin, so it cannot go in the accounts (the balance would be wrong).
    $keyboard = ['unit_id' => $lamashegu->id, 'name' => 'Yamaha keyboard', 'kind' => 'instrument', 'cost_minor' => 1_000_000,
        'bought_on' => today()->subDays(1461)->toDateString(), 'life_years' => 8, 'supplier' => 'Melcom'];
    $music = ['money_account_id' => $bank->id, 'category_id' => $cat('Music and equipment')->id];
    $this->actingAs($owner)->postJson('/api/property', $keyboard + $music)->assertStatus(422)
        ->assertJsonPath('message', fn ($m) => str_starts_with($m, "GCB current's records have nothing yet"));
    expect(Asset::query()->count())->toBe(0);
    // Once the bank's records reach back (an opening entry five years ago), the old purchase goes in on its own day.
    FinanceEntry::query()->create(['church_id' => $owner->church_id, 'unit_id' => $lamashegu->id, 'money_account_id' => $bank->id, 'kind' => 'income',
        'category_id' => $cat('Other income')->id, 'amount_minor' => 5_000_000, 'currency' => 'GHS', 'on' => today()->subYears(5)->toDateString(), 'status' => 'posted',
        'entered_by' => $owner->id]);
    $old = $this->actingAs($owner)->postJson('/api/property', ['name' => 'Old pulpit', 'kind' => 'furniture', 'cost_minor' => 200000, 'unit_id' => $lamashegu->id,
        'bought_on' => today()->subYears(3)->toDateString()] + $music)->assertCreated()->json('id');
    $this->actingAs($owner)->getJson("/api/property/{$old}")->assertJsonPath('bought_in_accounts', true);
    expect(FinanceEntry::query()->where('note', 'Property bought: Old pulpit')->sole()->on->toDateString())->toBe(today()->subYears(3)->toDateString());
    $this->actingAs($owner)->postJson('/api/property', ['name' => 'Older bench', 'kind' => 'furniture', 'cost_minor' => 100, 'unit_id' => $lamashegu->id,
        'bought_on' => today()->subYears(6)->toDateString()] + $music)->assertStatus(422);
    $id = $this->actingAs($owner)->postJson('/api/property', $keyboard)->assertCreated()->json('id');
    $a = $this->actingAs($owner)->getJson("/api/property/{$id}")->assertJsonPath('bought_in_accounts', false)->assertJsonPath('life_years', 8)->json();
    expect($a['book_minor'])->toBe(500000);
    // Bought today, recorded as an expense at once; no working life, so it stays at cost.
    $mixer = $this->actingAs($owner)->postJson('/api/property', ['unit_id' => $lamashegu->id, 'name' => 'Mixer', 'kind' => 'sound', 'cost_minor' => 250000] + $music)
        ->assertCreated()->json('id');
    $this->actingAs($owner)->getJson("/api/property/{$mixer}")->assertJsonPath('bought_in_accounts', true)->assertJsonPath('book_minor', 250000);
    expect(FinanceEntry::query()->where('note', 'Property bought: Mixer')->sole()->amount_minor)->toBe(-250000);
    $this->actingAs($owner)->getJson('/api/property')->assertJsonPath('book_minor', 950000)->assertJsonPath('value_minor', 1_450_000);
    $this->actingAs($owner)->postJson('/api/property', ['unit_id' => $lamashegu->id, 'name' => 'Gift chairs', 'kind' => 'furniture',
        'money_account_id' => $bank->id, 'category_id' => $cat('Music and equipment')->id])->assertStatus(422); // no cost, nothing to record

    // Moved to Bolgatanga: in its history; the Lamashegu pastor can no longer see it, nor move it there.
    $this->actingAs($lamPastor)->postJson("/api/property/{$id}/move", ['unit_id' => $bolga->id])->assertStatus(422);
    $this->actingAs($owner)->postJson("/api/property/{$id}/move", ['unit_id' => $lamashegu->id])->assertStatus(422)->assertJsonPath('message', 'It is already there.');
    $this->actingAs($owner)->postJson("/api/property/{$id}/move", ['unit_id' => $bolga->id, 'location' => 'Choir stand', 'note' => 'Lent for good'])->assertOk();
    $this->actingAs($owner)->getJson("/api/property/{$id}")->assertJsonPath('unit.name', 'Bolgatanga Assembly')->assertJsonPath('location', 'Choir stand')
        ->assertJsonPath('history.0.note', 'Moved from Lamashegu Assembly to Bolgatanga Assembly (Choir stand): Lent for good');
    $this->actingAs($lamPastor)->getJson("/api/property/{$id}")->assertNotFound();

    // A photo: only images, kept privately, served to those who see the item.
    $this->actingAs($owner)->post("/api/property/{$id}/photo", ['photo' => UploadedFile::fake()->create('notes.txt', 3, 'text/plain')], ['Accept' => 'application/json'])->assertStatus(422);
    $this->actingAs($owner)->post("/api/property/{$id}/photo", ['photo' => UploadedFile::fake()->image('keyboard.jpg', 400, 300)], ['Accept' => 'application/json'])
        ->assertOk()->assertJsonPath('photo', "/api/property/{$id}/photo");
    $path = Asset::query()->findOrFail($id)->photo_path;
    Storage::disk('local')->assertExists($path);
    $this->actingAs($owner)->get("/api/property/{$id}/photo")->assertOk();
    $this->actingAs($lamPastor)->get("/api/property/{$id}/photo")->assertNotFound();
    $this->actingAs($owner)->deleteJson("/api/property/{$id}/photo")->assertOk();
    Storage::disk('local')->assertMissing($path);

    // Sold, with the money recorded as income; worth nothing on the books after.
    $this->actingAs($owner)->postJson("/api/property/{$id}/dispose", ['how' => 'given', 'reason' => 'To a sister church', 'money_account_id' => $bank->id,
        'category_id' => $cat('Sales')->id])->assertStatus(422);
    $this->actingAs($owner)->postJson("/api/property/{$id}/dispose", ['how' => 'sold', 'amount_minor' => 300000, 'reason' => 'Replaced', 'buyer' => 'Kofi Boateng',
        'money_account_id' => $bank->id, 'category_id' => $cat('Sales')->id])->assertOk();
    $income = FinanceEntry::query()->where('note', 'Property sold: Yamaha keyboard')->sole();
    expect($income->amount_minor)->toBe(300000)->and($income->party)->toBe('Kofi Boateng');
    $this->actingAs($owner)->getJson("/api/property/{$id}?status=all")->assertJsonPath('sold_in_accounts', true)->assertJsonPath('book_minor', 0);
});
