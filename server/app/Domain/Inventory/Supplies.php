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
use Illuminate\Support\Str;
use Throwable;
use ZionEX\Platform\Audit\Recorder;

/**
 * Supplies and their stock (part 9b, paid extra `inventory`). Same reach as property: inventory.view to see,
 * inventory.manage to add supplies and record what came in, what was used and what a count found.
 * Stock is the sum of the moves. Moves are never changed; a mistake is undone by a reversal, with the reason.
 * Stock never goes below nothing: using more than is there is refused. Each move carries its value at average
 * cost, so what the stock is worth is the sum of the values, as the stock is the sum of the quantities.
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
     * the move records the difference. A delivery with a cost can be recorded as an expense in the accounts at once
     * (money_account_id and category_id).
     *
     * @param  array<string, mixed>  $d  kind, quantity, on, cost_minor, party, reference, note, money_account_id, category_id
     */
    public function move(User $by, SupplyItem $i, array $d): SupplyMove
    {
        $this->mustManage($by, $i);
        $this->mustBeKept($i);
        $kind = (string) ($d['kind'] ?? '');
        if (! in_array($kind, ['received', 'used', 'counted'], true)) {
            throw new InventoryException('Choose received, used or counted.');
        }
        $qty = $this->quantity($d['quantity'] ?? null, $kind === 'counted');
        $on = $this->onDay($d['on'] ?? null);
        $cost = $kind === 'received' ? ($d['cost_minor'] ?? null) : null;
        if ($cost !== null && (! is_numeric($cost) || (int) $cost < 0)) {
            throw new InventoryException('The cost is an amount from 0, or leave it empty.');
        }
        $cost = $cost === null ? null : (int) $cost;
        if (Money::wanted($d) && ($kind !== 'received' || ! $cost)) {
            throw new InventoryException('Only a delivery with its cost can be recorded as an expense.');
        }
        $note = mb_substr(trim((string) ($d['note'] ?? '')), 0, 255) ?: null;
        $party = mb_substr(trim((string) ($d['party'] ?? '')), 0, 120) ?: null;
        $reference = mb_substr(trim((string) ($d['reference'] ?? '')), 0, 60) ?: null;

        return $this->recorder->transaction(function () use ($by, $i, $kind, $qty, $on, $cost, $d, $note, $party, $reference) {
            // One move at a time per supply, so two people using the last ones cannot both succeed.
            [$have, $worth] = $this->locked($i);
            $change = match ($kind) {
                'received' => $qty, 'used' => -$qty, default => $qty - $have
            };
            if ($kind === 'used' && $qty > $have) {
                throw new InventoryException("Only {$have} {$i->measure} left.");
            }
            if ($kind === 'counted') {
                $note ??= $change === 0 ? 'Counted: it matched' : 'Counted';
            }
            $value = $kind === 'received' && $cost !== null ? $cost : self::valueOf($change, $have, $worth);
            $entry = Money::wanted($d) ? app(Money::class)->record($by, 'expense', $d, (int) $cost, $on, $party, $reference, "Supplies: {$qty} {$i->measure} of {$i->name}") : null;
            $m = $this->newMove($by, $i, $kind, $change, $value, $on, ['cost_minor' => $cost, 'party' => $party, 'reference' => $reference, 'note' => $note,
                'finance_entry_id' => $entry?->id]);

            return $this->recorder->save($by->actor(), $m, 'supply.'.$kind);
        });
    }

    /**
     * Supplies sent from one place to another: taken out here at their average cost and put in there with the same
     * value, as two moves that pair. At the other place it goes on the supply of the same name, or a new one.
     *
     * @param  array<string, mixed>  $d  unit_id, department_id, quantity, on, note
     */
    public function send(User $by, SupplyItem $i, array $d): SupplyMove
    {
        $this->mustManage($by, $i);
        $this->mustBeKept($i);
        $to = ChurchUnit::query()->where('church_id', $by->church_id)->where('is_active', true)->find($d['unit_id'] ?? null);
        if (! $to) {
            throw new InventoryException('Choose an open place to send it to.');
        }
        if ($to->id === $i->unit_id) {
            throw new InventoryException('Choose another place: it is already kept here.');
        }
        $qty = $this->quantity($d['quantity'] ?? null, false);
        $on = $this->onDay($d['on'] ?? null);
        $note = mb_substr(trim((string) ($d['note'] ?? '')), 0, 255) ?: null;
        $there = SupplyItem::query()->where('unit_id', $to->id)->whereRaw('lower(name) = ?', [mb_strtolower($i->name)])->first();
        if ($there && mb_strtolower($there->measure) !== mb_strtolower($i->measure)) {
            throw new InventoryException("{$to->name} counts {$there->name} in {$there->measure}, not {$i->measure}.");
        }
        if ($there && ! $there->is_active) {
            throw new InventoryException("{$to->name} no longer keeps {$there->name}.");
        }
        $there ??= new SupplyItem(['church_id' => $i->church_id, 'unit_id' => $to->id, 'department_id' => $this->department($by, $d['department_id'] ?? null),
            'name' => $i->name, 'measure' => $i->measure, 'created_by' => $by->id]);
        if (! $this->mayManage($by, $there)) {
            throw new InventoryException("You may not keep supplies at {$to->name}.");
        }

        return $this->recorder->transaction(function () use ($by, $i, $there, $qty, $on, $note, $to) {
            [$have, $worth] = $this->locked($i);
            if ($qty > $have) {
                throw new InventoryException("Only {$have} {$i->measure} left.");
            }
            if (! $there->exists) {
                $this->recorder->save($by->actor(), $there, 'supply.added');
            }
            $value = self::valueOf(-$qty, $have, $worth);
            $pair = (string) Str::uuid7();
            $out = $this->recorder->save($by->actor(), $this->newMove($by, $i, 'sent', -$qty, $value, $on, ['party' => $to->name, 'note' => $note, 'pair_id' => $pair]), 'supply.sent');
            $this->recorder->save($by->actor(), $this->newMove($by, $there, 'arrived', $qty, -$value, $on, ['party' => $i->unit?->name, 'note' => $note, 'pair_id' => $pair]), 'supply.arrived');

            return $out;
        });
    }

    /**
     * A mistake undone: a move of the opposite amount and value, with the reason. The first is never changed. Both
     * sides of supplies sent are undone together, and an expense recorded with a delivery is reversed too.
     */
    public function reverse(User $by, SupplyMove $m, string $reason): SupplyMove
    {
        if ($m->kind === 'reversal') {
            throw new InventoryException('A reversal cannot be reversed.');
        }
        $reason = trim($reason);
        if (mb_strlen($reason) < 3) {
            throw new InventoryException('Say why it is reversed.');
        }
        $sides = $m->pair_id ? SupplyMove::query()->where('pair_id', $m->pair_id)->where('kind', '!=', 'reversal')->with('item.unit')->get() : collect([$m]);
        foreach ($sides as $side) {
            $this->mustManage($by, $side->item);
        }

        return $this->recorder->transaction(function () use ($by, $m, $sides, $reason) {
            $back = null;
            // The side that took stock in is undone first, so a place that has used what arrived cannot go below nothing.
            foreach ($sides->sortByDesc('quantity') as $side) {
                [$have, $worth] = $this->locked($side->item);
                if (SupplyMove::query()->where('reverses_id', $side->id)->exists()) {
                    throw new InventoryException('It is already reversed.');
                }
                if ($have - $side->quantity < 0) {
                    throw new InventoryException(count($sides) > 1 ? "{$side->item->unit?->name} has used some of what arrived; undoing it would leave less than nothing."
                        : 'Undoing this would leave less than nothing in stock; some has been used since.');
                }
                // The value goes back too, but never below nothing, and to nothing when the last of it goes.
                $value = $have - $side->quantity === 0 ? -$worth : max(-$side->value_minor, -$worth);
                $r = $this->recorder->save($by->actor(), $this->newMove($by, $side->item, 'reversal', -$side->quantity, $value, today()->toDateString(),
                    ['note' => mb_substr($reason, 0, 255), 'reverses_id' => $side->id]), 'supply.reversed', $reason);
                $back = $side->id === $m->id ? $r : $back;
            }
            app(Money::class)->undo($by, $m->finance_entry_id, $reason);

            return $back;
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

    /** Lock the supply and give what is on hand and what it is worth. @return array{int, int} */
    private function locked(SupplyItem $i): array
    {
        SupplyItem::query()->whereKey($i->id)->lockForUpdate()->first();
        $t = SupplyMove::query()->where('item_id', $i->id)->selectRaw('coalesce(sum(quantity), 0) as q, coalesce(sum(value_minor), 0) as v')->first();

        return [(int) $t->q, (int) $t->v];
    }

    /**
     * What a change in stock is worth at the average cost. Taking the last of it takes all the value left, so no
     * pennies are stranded by rounding. A gift, or a count that finds more, comes in at the average cost too.
     */
    public static function valueOf(int $change, int $have, int $worth): int
    {
        if ($change === 0 || $have <= 0 || $worth <= 0) {
            return 0;
        }
        if ($change < 0 && -$change >= $have) {
            return -$worth;
        }

        return (int) round($change * $worth / $have);
    }

    private function newMove(User $by, SupplyItem $i, string $kind, int $qty, int $value, string $on, array $more = []): SupplyMove
    {
        $currency = ($more['cost_minor'] ?? null) !== null ? $this->currency($i) : null;

        return new SupplyMove(['church_id' => $i->church_id, 'item_id' => $i->id, 'kind' => $kind, 'quantity' => $qty, 'value_minor' => $value, 'on' => $on,
            'currency' => $currency, 'by' => $by->id] + $more);
    }

    public function currency(SupplyItem $i): string
    {
        return (string) (Church::query()->whereKey($i->church_id)->value('currency') ?: 'GHS');
    }

    private function quantity(mixed $qty, bool $zeroOk): int
    {
        if (! is_numeric($qty) || (int) $qty != $qty || (int) $qty < 0 || (! $zeroOk && (int) $qty === 0) || (int) $qty > 1_000_000) {
            throw new InventoryException($zeroOk ? 'Give how many were found, in whole numbers.' : 'Give how many, in whole numbers.');
        }

        return (int) $qty;
    }

    private function onDay(mixed $v): string
    {
        $on = $this->day($v) ?? today()->toDateString();
        if ($on > today()->toDateString()) {
            throw new InventoryException('It cannot be on a day still to come.');
        }

        return $on;
    }

    private function mustBeKept(SupplyItem $i): void
    {
        if (! $i->is_active) {
            throw new InventoryException('This supply is no longer kept.');
        }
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
