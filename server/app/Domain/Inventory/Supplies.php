<?php

namespace App\Domain\Inventory;

use App\Models\Church;
use App\Models\ChurchUnit;
use App\Models\Department;
use App\Models\SupplyItem;
use App\Models\SupplyMove;
use App\Models\User;
use App\Security\Authorizer;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;
use ZionEX\Platform\Audit\Recorder;

/**
 * Supplies and their stock (part 9b, paid extra `inventory`). Same reach as property: inventory.view to see,
 * inventory.manage to add supplies and record what came in, what was used and what a count found.
 * Stock is the sum of the moves. Moves are never changed; a mistake is undone by a reversal, with the reason.
 * Stock never goes below nothing: using more than is there is refused.
 */
final class Supplies
{
    public function __construct(private readonly Recorder $recorder, private readonly Authorizer $authz, private readonly Reach $reach) {}

    public function visible(User $me): Builder
    {
        return $this->reach->limit(SupplyItem::query()->where('church_id', $me->church_id), $me, 'inventory.view');
    }

    public function mayManage(User $me, SupplyItem $i): bool
    {
        return $this->authz->allows($me, 'inventory.manage', $this->reach->scope($i->unit_id, $i->department_id, $i->unit));
    }

    /** Places, and departments there, where the person may add supplies. @return list<array{unit: ChurchUnit, department_id: ?string}> */
    public function reachToAdd(User $me): array
    {
        return $this->reach->placesToAdd($me);
    }

    /** @param array<string, mixed> $d name, measure, location, low_at, note, department_id */
    public function add(User $by, ChurchUnit $at, array $d): SupplyItem
    {
        if ($at->church_id !== $by->church_id || ! $at->is_active) {
            throw new InventoryException('Choose an open place for the supply.');
        }
        $i = new SupplyItem(['church_id' => $by->church_id, 'unit_id' => $at->id, 'created_by' => $by->id, 'department_id' => $this->department($by, $d['department_id'] ?? null)]);
        $i->fill($this->details($d));
        if (! $this->mayManage($by, $i)) {
            throw new InventoryException('You may not add supplies there.');
        }
        $this->mustBeNew($i);

        return $this->recorder->transaction(fn () => $this->recorder->save($by->actor(), $i, 'supply.added'));
    }

    public function update(User $by, SupplyItem $i, array $d): SupplyItem
    {
        $this->mustManage($by, $i);
        $i->fill($this->details($d) + ['is_active' => (bool) ($d['is_active'] ?? true)]);
        $this->mustBeNew($i);

        return $this->recorder->transaction(fn () => $this->recorder->save($by->actor(), $i, 'supply.updated'));
    }

    /**
     * Received (a delivery or a gift), used, or counted. For a count, the quantity is what was found on the shelf;
     * the move records the difference.
     *
     * @param  array<string, mixed>  $d  kind, quantity, on, cost_minor, party, reference, note
     */
    public function move(User $by, SupplyItem $i, array $d): SupplyMove
    {
        $this->mustManage($by, $i);
        if (! $i->is_active) {
            throw new InventoryException('This supply is no longer kept.');
        }
        $kind = (string) ($d['kind'] ?? '');
        if (! in_array($kind, ['received', 'used', 'counted'], true)) {
            throw new InventoryException('Choose received, used or counted.');
        }
        $qty = $d['quantity'] ?? null;
        if (! is_numeric($qty) || (int) $qty != $qty || (int) $qty < 0 || ($kind !== 'counted' && (int) $qty === 0) || (int) $qty > 1_000_000) {
            throw new InventoryException($kind === 'counted' ? 'Give how many were found, in whole numbers.' : 'Give how many, in whole numbers.');
        }
        $qty = (int) $qty;
        $on = $this->day($d['on'] ?? null) ?? today()->toDateString();
        if ($on > today()->toDateString()) {
            throw new InventoryException('It cannot be on a day still to come.');
        }
        $cost = $kind === 'received' ? ($d['cost_minor'] ?? null) : null;
        if ($cost !== null && (! is_numeric($cost) || (int) $cost < 0)) {
            throw new InventoryException('The cost is an amount from 0, or leave it empty.');
        }
        $note = mb_substr(trim((string) ($d['note'] ?? '')), 0, 255) ?: null;
        if ($kind === 'counted' && $note === null) {
            // A count that does not match what was recorded needs a word on why; one that matches is still worth keeping.
            $note = 'Counted';
        }

        return $this->recorder->transaction(function () use ($by, $i, $kind, $qty, $on, $cost, $d, $note) {
            // One move at a time per supply, so two people using the last ones cannot both succeed.
            SupplyItem::query()->whereKey($i->id)->lockForUpdate()->first();
            $have = $i->onHand();
            $change = match ($kind) {
                'received' => $qty, 'used' => -$qty, default => $qty - $have
            };
            if ($kind === 'used' && $qty > $have) {
                throw new InventoryException("Only {$have} {$i->measure} left.");
            }
            if ($kind === 'counted' && $change === 0) {
                $note = $note === 'Counted' ? 'Counted: it matched' : $note;
            }
            $m = new SupplyMove(['church_id' => $i->church_id, 'item_id' => $i->id, 'kind' => $kind, 'quantity' => $change, 'on' => $on,
                'cost_minor' => $cost === null ? null : (int) $cost, 'currency' => $cost === null ? null : (Church::query()->whereKey($i->church_id)->value('currency') ?: 'GHS'),
                'party' => mb_substr(trim((string) ($d['party'] ?? '')), 0, 120) ?: null, 'reference' => mb_substr(trim((string) ($d['reference'] ?? '')), 0, 60) ?: null,
                'note' => $note, 'by' => $by->id]);

            return $this->recorder->save($by->actor(), $m, 'supply.'.$kind);
        });
    }

    /** A mistake undone: a move of the opposite amount, with the reason. The first is never changed. */
    public function reverse(User $by, SupplyMove $m, string $reason): SupplyMove
    {
        $i = $m->item;
        $this->mustManage($by, $i);
        if ($m->kind === 'reversal') {
            throw new InventoryException('A reversal cannot be reversed.');
        }
        $reason = trim($reason);
        if (mb_strlen($reason) < 3) {
            throw new InventoryException('Say why it is reversed.');
        }

        return $this->recorder->transaction(function () use ($by, $i, $m, $reason) {
            SupplyItem::query()->whereKey($i->id)->lockForUpdate()->first();
            if (SupplyMove::query()->where('reverses_id', $m->id)->exists()) {
                throw new InventoryException('It is already reversed.');
            }
            if ($i->onHand() - $m->quantity < 0) {
                throw new InventoryException('Undoing this would leave less than nothing in stock; some has been used since.');
            }
            $back = new SupplyMove(['church_id' => $m->church_id, 'item_id' => $m->item_id, 'kind' => 'reversal', 'quantity' => -$m->quantity, 'on' => today()->toDateString(),
                'note' => mb_substr($reason, 0, 255), 'reverses_id' => $m->id, 'by' => $by->id]);

            return $this->recorder->save($by->actor(), $back, 'supply.reversed', $reason);
        });
    }

    /** Supplies at or below their warning level, at places the person manages. */
    public function low(User $me): Builder
    {
        return self::whereLow($this->reach->limit(SupplyItem::query()->where('church_id', $me->church_id), $me, 'inventory.manage'));
    }

    /** Only open supplies whose stock is at or below their warning level. */
    public static function whereLow(Builder $q): Builder
    {
        $stock = DB::table('supply_moves')->selectRaw('coalesce(sum(quantity), 0)')->whereColumn('supply_moves.item_id', 'supply_items.id');

        return $q->where('is_active', true)->whereNotNull('low_at')->whereRaw('('.$stock->toSql().') <= low_at', $stock->getBindings());
    }

    // ---- Helpers ----------------------------------------------------------------------------------------------------

    private function details(array $d): array
    {
        $name = trim((string) ($d['name'] ?? ''));
        $measure = trim((string) ($d['measure'] ?? ''));
        if ($name === '' || $measure === '') {
            throw new InventoryException($name === '' ? 'Give the supply a name.' : 'Say what it is counted in: packs, bottles, pieces.');
        }
        $low = $d['low_at'] ?? null;
        if ($low !== null && $low !== '' && (! is_numeric($low) || (int) $low < 0)) {
            throw new InventoryException('Warn at a number from 0, or leave it empty.');
        }

        return ['name' => mb_substr($name, 0, 150), 'measure' => mb_substr($measure, 0, 30), 'location' => mb_substr(trim((string) ($d['location'] ?? '')), 0, 120) ?: null,
            'low_at' => $low === null || $low === '' ? null : (int) $low, 'note' => mb_substr(trim((string) ($d['note'] ?? '')), 0, 255) ?: null];
    }

    private function mustBeNew(SupplyItem $i): void
    {
        $taken = SupplyItem::query()->where('unit_id', $i->unit_id)->whereRaw('lower(name) = ?', [mb_strtolower($i->name)])
            ->when($i->exists, fn ($q) => $q->whereKeyNot($i->id))->exists();
        if ($taken) {
            throw new InventoryException("There is already a supply called {$i->name} there.");
        }
    }

    private function department(User $by, ?string $id): ?string
    {
        if ($id === null || $id === '') {
            return null;
        }
        $d = Department::query()->where('church_id', $by->church_id)->find($id);
        if (! $d) {
            throw new InventoryException('There is no such department.');
        }

        return $d->id;
    }

    private function day(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse((string) $v)->toDateString();
        } catch (Throwable) {
            throw new InventoryException('Check the date.');
        }
    }

    private function mustManage(User $by, SupplyItem $i): void
    {
        if (! $this->mayManage($by, $i)) {
            throw new InventoryException('You may not do that here.');
        }
    }
}
