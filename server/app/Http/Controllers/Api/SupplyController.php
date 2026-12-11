<?php

namespace App\Http\Controllers\Api;

use App\Domain\Inventory\Money;
use App\Domain\Inventory\Supplies;
use App\Models\Church;
use App\Models\Department;
use App\Models\SupplyItem;
use App\Models\SupplyMove;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Supplies and their stock (part 9b): the list with what is on hand, one supply with its moves, and recording moves. */
final class SupplyController
{
    use Concerns;

    public function index(Request $request, Supplies $supplies): JsonResponse
    {
        $me = $this->me($request);
        $f = $request->validate(['q' => 'nullable|string|max:100', 'unit_id' => 'nullable|uuid', 'low' => 'nullable|boolean', 'inactive' => 'nullable|boolean',
            'all' => 'nullable|boolean']);
        $sum = fn (string $col) => DB::table('supply_moves')->selectRaw("coalesce(sum({$col}), 0)")->whereColumn('supply_moves.item_id', 'supply_items.id');
        $query = $supplies->visible($me)
            ->when($f['low'] ?? false, fn ($q) => Supplies::whereLow($q))
            ->when(! ($f['inactive'] ?? false), fn ($q) => $q->where('is_active', true))
            ->when($f['unit_id'] ?? null, fn ($q, $v) => $q->whereIn('unit_id', MemberController::placesUnder($this->unit($request, $v))))
            ->when($f['q'] ?? null, function ($q, $v) {
                $like = '%'.addcslashes($v, '%_\\').'%';
                $q->where(fn ($w) => $w->where('name', 'ilike', $like)->orWhere('location', 'ilike', $like));
            });
        $rows = $query->select('supply_items.*')->selectSub($sum('quantity'), 'on_hand')->selectSub($sum('value_minor'), 'worth')->with('unit:id,name', 'department:id,name')
            ->orderBy('name')->limit(($f['all'] ?? false) ? 5000 : 1000)->get();

        return response()->json(['rows' => $rows->map(fn (SupplyItem $i) => self::row($i, (int) $i->on_hand, (int) $i->worth)),
            'value_minor' => (int) $rows->sum('worth'), 'currency' => self::currency($me->church_id), 'can_add' => $supplies->reachToAdd($me) !== []]);
    }

    /** Where the person may add supplies. */
    public function options(Request $request, Supplies $supplies): JsonResponse
    {
        $me = $this->me($request);
        $places = collect($supplies->reachToAdd($me));
        abort_if($places->isEmpty(), 403, 'You may not do that here.');
        $departments = Department::query()->where('church_id', $me->church_id)->orderBy('name')->get(['id', 'name'])->keyBy('id');

        return response()->json(['places' => $places->map(fn ($x) => ['unit_id' => $x['unit']->id, 'name' => $x['unit']->name, 'department_id' => $x['department_id'],
            'department' => $x['department_id'] ? $departments[$x['department_id']]?->name : null])->sortBy('name')->values()]);
    }

    public function store(Request $request, Supplies $supplies): JsonResponse
    {
        $d = $this->rules($request) + $request->validate(['unit_id' => 'required|uuid', 'department_id' => 'nullable|uuid']);
        $i = $supplies->add($this->me($request), $this->unit($request, $d['unit_id']), $d);

        return response()->json(['id' => $i->id], 201);
    }

    public function show(Request $request, Supplies $supplies, Money $money, string $id): JsonResponse
    {
        $me = $this->me($request);
        $i = $this->item($request, $supplies, $id);
        $moves = $i->moves()->with('doer:id,name')->withExists('reversal')->latest('on')->latest('created_at')->orderByDesc('id')->limit(500)->get();
        $manage = $supplies->mayManage($me, $i);

        $totals = $i->moves()->selectRaw('coalesce(sum(quantity), 0) as q, coalesce(sum(value_minor), 0) as v')->first();

        return response()->json(self::row($i->load('unit:id,name', 'department:id,name'), (int) $totals->q, (int) $totals->v) + [
            'moves' => $moves->map(fn (SupplyMove $m) => ['id' => $m->id, 'kind' => $m->kind, 'quantity' => $m->quantity, 'value_minor' => $m->value_minor,
                'on' => $m->on->toDateString(), 'cost_minor' => $m->cost_minor, 'currency' => $m->currency, 'party' => $m->party, 'reference' => $m->reference, 'note' => $m->note,
                'in_accounts' => $m->finance_entry_id !== null, 'paired' => $m->pair_id !== null,
                'by' => $m->doer?->name, 'reverses_id' => $m->reverses_id, 'reversed' => (bool) $m->reversal_exists,
                'can_reverse' => $manage && $m->kind !== 'reversal' && ! $m->reversal_exists]),
            'kinds' => SupplyMove::KINDS, 'currency' => self::currency($me->church_id), 'can' => ['manage' => $manage],
            'money' => $manage ? $money->options($me) : null,
        ]);
    }

    public function update(Request $request, Supplies $supplies, string $id): JsonResponse
    {
        $d = $this->rules($request) + $request->validate(['is_active' => 'nullable|boolean']);
        $supplies->update($this->me($request), $this->item($request, $supplies, $id), $d);

        return response()->json(['ok' => true]);
    }

    public function move(Request $request, Supplies $supplies, string $id): JsonResponse
    {
        $d = $request->validate(['kind' => 'required|string|max:10', 'quantity' => 'required|integer|min:0|max:1000000', 'on' => 'nullable|date',
            'cost_minor' => 'nullable|integer|min:0', 'party' => 'nullable|string|max:120', 'reference' => 'nullable|string|max:60', 'note' => 'nullable|string|max:255',
            'money_account_id' => 'nullable|uuid', 'category_id' => 'nullable|uuid']);
        $m = $supplies->move($this->me($request), $this->item($request, $supplies, $id), $d);

        return response()->json(['id' => $m->id, 'quantity' => $m->quantity, 'value_minor' => $m->value_minor], 201);
    }

    /** Supplies sent to another place. */
    public function send(Request $request, Supplies $supplies, string $id): JsonResponse
    {
        $d = $request->validate(['unit_id' => 'required|uuid', 'department_id' => 'nullable|uuid', 'quantity' => 'required|integer|min:1|max:1000000',
            'on' => 'nullable|date', 'note' => 'nullable|string|max:255']);
        $m = $supplies->send($this->me($request), $this->item($request, $supplies, $id), $d);

        return response()->json(['id' => $m->id, 'quantity' => $m->quantity], 201);
    }

    public function reverse(Request $request, Supplies $supplies, string $id): JsonResponse
    {
        $me = $this->me($request);
        $m = SupplyMove::query()->where('church_id', $me->church_id)->findOrFail($id);
        $this->item($request, $supplies, $m->item_id);
        $supplies->reverse($me, $m, (string) $request->validate(['reason' => 'required|string|max:255'])['reason']);

        return response()->json(['ok' => true]);
    }

    /** Every move of the supplies the person sees, for the export. */
    public function moves(Request $request, Supplies $supplies): JsonResponse
    {
        $me = $this->me($request);
        $f = $request->validate(['item_id' => 'nullable|uuid', 'from' => 'nullable|date', 'to' => 'nullable|date']);
        $rows = SupplyMove::query()->whereIn('item_id', $supplies->visible($me)->select('id'))
            ->when($f['item_id'] ?? null, fn ($q, $v) => $q->where('item_id', $v))
            ->when($f['from'] ?? null, fn ($q, $v) => $q->where('on', '>=', $v))->when($f['to'] ?? null, fn ($q, $v) => $q->where('on', '<=', $v))
            ->with('item:id,name,measure,unit_id', 'item.unit:id,name', 'doer:id,name')->orderBy('on')->orderBy('created_at')->limit(20000)->get();

        return response()->json(['rows' => $rows->map(fn (SupplyMove $m) => ['on' => $m->on->toDateString(), 'item' => $m->item->name, 'measure' => $m->item->measure,
            'place' => $m->item->unit?->name, 'kind' => $m->kind, 'quantity' => $m->quantity, 'value_minor' => $m->value_minor, 'cost_minor' => $m->cost_minor, 'currency' => $m->currency,
            'party' => $m->party, 'reference' => $m->reference, 'note' => $m->note, 'by' => $m->doer?->name]), 'kinds' => SupplyMove::KINDS]);
    }

    private function item(Request $request, Supplies $supplies, string $id): SupplyItem
    {
        return $supplies->visible($this->me($request))->findOrFail($id);
    }

    private function rules(Request $request): array
    {
        return $request->validate(['name' => 'required|string|max:150', 'measure' => 'required|string|max:30', 'location' => 'nullable|string|max:120',
            'low_at' => 'nullable|integer|min:0', 'note' => 'nullable|string|max:255']);
    }

    private static function currency(string $churchId): string
    {
        return (string) (Church::query()->whereKey($churchId)->value('currency') ?: 'GHS');
    }

    private static function row(SupplyItem $i, int $onHand, int $worth): array
    {
        return ['id' => $i->id, 'name' => $i->name, 'measure' => $i->measure, 'location' => $i->location, 'low_at' => $i->low_at, 'note' => $i->note,
            'is_active' => $i->is_active, 'unit' => ['id' => $i->unit_id, 'name' => $i->unit?->name],
            'department' => $i->department ? ['id' => $i->department_id, 'name' => $i->department->name] : null,
            'on_hand' => $onHand, 'value_minor' => $worth, 'unit_cost_minor' => $onHand > 0 ? (int) round($worth / $onHand) : null,
            'low' => $i->low_at !== null && $onHand <= $i->low_at];
    }
}
