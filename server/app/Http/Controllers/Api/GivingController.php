<?php

namespace App\Http\Controllers\Api;

use App\Domain\Giving\Giving;
use App\Models\Church;
use App\Models\ChurchUnit;
use App\Models\Gift;
use App\Models\GivingFund;
use App\Models\Member;
use App\Models\OfferingCount;
use App\Models\Pledge;
use App\Security\Authorizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Giving (part 7a): gifts, offering counts, pledges, funds, a member's statement, totals. */
final class GivingController
{
    use Concerns;

    /** What the screens need: funds, the places where the person records or sees giving, the currency and its cash. */
    public function options(Request $request, Giving $giving, Authorizer $authz): JsonResponse
    {
        $me = $this->me($request);
        $see = $authz->reach($me, 'giving.view');
        $record = $authz->reach($me, 'giving.record');
        abort_if($see === [] && $record === [], 403, 'You may not see giving.');
        $currency = (string) (Church::query()->whereKey($me->church_id)->value('currency') ?: 'GHS');
        $places = fn (array $ids) => ChurchUnit::query()->where('church_id', $me->church_id)->where('is_active', true)->whereIn('id', $ids)
            ->orderByRaw("case level when 'head_office' then 0 when 'area' then 1 when 'district' then 2 else 3 end")->orderBy('name')->get(['id', 'name', 'level']);

        return response()->json([
            'funds' => collect($giving->funds($me->church_id, true))->map(fn (GivingFund $f) => ['id' => $f->id, 'name' => $f->name, 'kind' => $f->kind, 'is_active' => $f->is_active]),
            'kinds' => GivingFund::KINDS, 'methods' => Gift::METHODS, 'method_labels' => Gift::LABELS, 'currency' => $currency, 'cash' => Giving::CASH[$currency] ?? [],
            'record_at' => $places($record), 'see_at' => $places($see), 'can_keep_funds' => $authz->allows($me, 'giving.record'),
        ]);
    }

    /** Members to pick for a gift or pledge, at the places where the person records or sees giving: name, number, place only. */
    public function people(Request $request, Authorizer $authz): JsonResponse
    {
        $me = $this->me($request);
        $q = trim((string) $request->validate(['q' => 'required|string|min:2|max:100'])['q']);
        $places = array_unique([...$authz->reach($me, 'giving.record'), ...$authz->reach($me, 'giving.view')]);
        $like = '%'.addcslashes($q, '%_\\').'%';
        $rows = Member::query()->where('church_id', $me->church_id)->whereIn('unit_id', $places)->whereNull('erased_at')
            ->where(fn ($w) => $w->whereRaw("concat(first_name, ' ', last_name) ilike ?", [$like])->orWhere('phone', 'ilike', $like)
                ->when(Member::numberFrom($q) !== null, fn ($x) => $x->orWhere('number', Member::numberFrom($q))))
            ->with('unit:id,name')->orderBy('last_name')->orderBy('first_name')->limit(10)->get();

        return response()->json(['rows' => $rows->map(fn (Member $m) => ['id' => $m->id, 'name' => $m->name(), 'number' => $m->reference(), 'unit' => $m->unit?->name])]);
    }

    public function index(Request $request, Giving $giving): JsonResponse
    {
        $me = $this->me($request);
        $f = $request->validate(['from' => 'nullable|date', 'to' => 'nullable|date', 'fund_id' => 'nullable|uuid', 'unit_id' => 'nullable|uuid',
            'method' => 'nullable|string|max:8', 'member_id' => 'nullable|uuid', 'q' => 'nullable|string|max:100', 'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:200', 'all' => 'nullable|boolean', 'project_id' => 'nullable|uuid']);
        $query = $this->filtered($giving->visible($me), $f);
        $total = (clone $query)->count();
        $sum = (int) (clone $query)->sum('amount_minor');
        $per = ($f['all'] ?? false) ? 5000 : ($f['per_page'] ?? 50);
        $page = ($f['all'] ?? false) ? 1 : ($f['page'] ?? 1);
        $manage = app(Authorizer::class)->reach($me, 'giving.record');
        $rows = $query->with('fund:id,name', 'unit:id,name', 'member:id,church_id,first_name,last_name,number', 'recorder:id,name', 'project:id,name,number')->withExists('reversal')
            ->orderByDesc('given_on')->orderByDesc('created_at')->offset(($page - 1) * $per)->limit($per)->get();

        return response()->json(['rows' => $rows->map(fn (Gift $g) => self::row($g) + ['can_reverse' => in_array($g->unit_id, $manage, true)
            && $g->amount_minor > 0 && ! $g->reversal_exists && $g->count_id === null]), 'total' => $total, 'sum_minor' => $sum, 'page' => $page, 'per_page' => $per]);
    }

    public function show(Request $request, Giving $giving, string $id): JsonResponse
    {
        $g = $giving->visible($this->me($request))->with('fund:id,name', 'unit', 'member:id,church_id,first_name,last_name,number', 'recorder:id,name')->findOrFail($id);

        $mayReverse = app(Authorizer::class)->allows($this->me($request), 'giving.record', $g->unit) && $g->amount_minor > 0 && $g->count_id === null
            && ! Gift::query()->where('reverses_id', $g->id)->exists();

        return response()->json(self::row($g) + ['church' => Church::query()->whereKey($g->church_id)->value('name'), 'can_reverse' => $mayReverse]);
    }

    public function store(Request $request, Giving $giving): JsonResponse
    {
        $d = $request->validate(['unit_id' => 'required|uuid', 'member_id' => 'nullable|uuid', 'giver_name' => 'nullable|string|max:120', 'fund_id' => 'required|uuid',
            'amount_minor' => 'required|integer|min:1', 'method' => 'required|string|max:8', 'reference' => 'nullable|string|max:60', 'given_on' => 'required|date',
            'pledge_id' => 'nullable|uuid', 'note' => 'nullable|string|max:255', 'project_id' => 'nullable|uuid']);
        $g = $giving->record($this->me($request), $this->unit($request, $d['unit_id']), $d);

        return response()->json(['id' => $g->id, 'receipt_no' => $g->receipt_no], 201);
    }

    public function reverse(Request $request, Giving $giving, string $id): JsonResponse
    {
        $reason = (string) $request->validate(['reason' => 'required|string|max:255'])['reason'];
        $g = $giving->visible($this->me($request))->findOrFail($id);

        return response()->json(['id' => $giving->reverse($this->me($request), $g, $reason)->id]);
    }

    // ---- Offering counts --------------------------------------------------------------------------------------------

    public function counts(Request $request, Giving $giving, Authorizer $authz): JsonResponse
    {
        $me = $this->me($request);
        $f = $request->validate(['status' => 'nullable|in:open,confirmed,cancelled', 'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:200']);
        $places = array_unique([...$authz->reach($me, 'giving.view'), ...$authz->reach($me, 'giving.record')]);
        $query = OfferingCount::query()->where('church_id', $me->church_id)->whereIn('unit_id', $places)->where('status', $f['status'] ?? 'open');
        $total = (clone $query)->count();
        $per = ($f['all'] ?? false) ? 5000 : ($f['per_page'] ?? 50);
        $page = ($f['all'] ?? false) ? 1 : ($f['page'] ?? 1);
        $rows = $query->with('unit:id,name', 'counter:id,name', 'confirmer:id,name')->orderByDesc('counted_on')->orderByDesc('created_at')
            ->offset(($page - 1) * $per)->limit($per)->get();

        return response()->json(['rows' => $rows->map(fn (OfferingCount $c) => $this->countRow($c, $me->id)), 'total' => $total, 'page' => $page, 'per_page' => $per,
            'open' => OfferingCount::query()->where('church_id', $me->church_id)->whereIn('unit_id', $places)->where('status', 'open')->count()]);
    }

    public function count(Request $request, string $id): JsonResponse
    {
        return response()->json($this->countRow($this->findCount($request, $id), $this->me($request)->id));
    }

    public function saveCount(Request $request, Giving $giving, ?string $id = null): JsonResponse
    {
        $d = $request->validate(['unit_id' => 'required|uuid', 'counted_on' => 'required|date', 'service' => 'nullable|string|max:80',
            'notes_coins' => 'nullable|array', 'lines' => 'present|array', 'lines.*.fund_id' => 'required|uuid', 'lines.*.amount_minor' => 'required|integer|min:0',
            'note' => 'nullable|string|max:255']);
        $c = $giving->saveCount($this->me($request), $id ? $this->findCount($request, $id) : null, $this->unit($request, $d['unit_id']), $d);

        return response()->json(['id' => $c->id], $id ? 200 : 201);
    }

    public function confirmCount(Request $request, Giving $giving, string $id): JsonResponse
    {
        return response()->json($this->countRow($giving->confirmCount($this->me($request), $this->findCount($request, $id)), $this->me($request)->id));
    }

    public function cancelCount(Request $request, Giving $giving, string $id): JsonResponse
    {
        $reason = (string) $request->validate(['reason' => 'required|string|max:255'])['reason'];

        return response()->json($this->countRow($giving->cancelCount($this->me($request), $this->findCount($request, $id), $reason), $this->me($request)->id));
    }

    // ---- Pledges ----------------------------------------------------------------------------------------------------

    public function pledges(Request $request, Authorizer $authz): JsonResponse
    {
        $me = $this->me($request);
        $f = $request->validate(['status' => 'nullable|in:open,cancelled', 'member_id' => 'nullable|uuid', 'q' => 'nullable|string|max:100',
            'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:200', 'all' => 'nullable|boolean']);
        $query = Pledge::query()->where('church_id', $me->church_id)->whereIn('unit_id', $authz->reach($me, 'giving.view'))->where('status', $f['status'] ?? 'open')
            ->when($f['member_id'] ?? null, fn ($q, $v) => $q->where('member_id', $v))
            ->when($f['q'] ?? null, fn ($q, $v) => $q->whereHas('member', fn ($m) => $m->whereRaw("concat(first_name, ' ', last_name) ilike ?", ['%'.addcslashes($v, '%_\\').'%'])));
        $total = (clone $query)->count();
        $per = ($f['all'] ?? false) ? 5000 : ($f['per_page'] ?? 50);
        $page = ($f['all'] ?? false) ? 1 : ($f['page'] ?? 1);
        $manage = $authz->reach($me, 'giving.record');
        $rows = $query->with('member:id,church_id,first_name,last_name,number', 'fund:id,name')->withSum('gifts', 'amount_minor')
            ->orderBy('due_on')->orderByDesc('pledged_on')->offset(($page - 1) * $per)->limit($per)->get();

        return response()->json(['rows' => $rows->map(fn (Pledge $p) => ['id' => $p->id, 'member' => ['id' => $p->member_id, 'name' => $p->member?->name()],
            'fund' => ['id' => $p->fund_id, 'name' => $p->fund?->name], 'amount_minor' => $p->amount_minor, 'given_minor' => (int) $p->gifts_sum_amount_minor,
            'currency' => $p->currency, 'pledged_on' => $p->pledged_on->toDateString(), 'due_on' => $p->due_on?->toDateString(), 'note' => $p->note,
            'status' => $p->status, 'cancel_reason' => $p->cancel_reason, 'can_manage' => in_array($p->unit_id, $manage, true)]),
            'total' => $total, 'page' => $page, 'per_page' => $per]);
    }

    public function pledge(Request $request, Giving $giving): JsonResponse
    {
        $d = $request->validate(['member_id' => 'required|uuid', 'fund_id' => 'required|uuid', 'amount_minor' => 'required|integer|min:1',
            'pledged_on' => 'required|date', 'due_on' => 'nullable|date', 'note' => 'nullable|string|max:255']);

        return response()->json(['id' => $giving->pledge($this->me($request), $d)->id], 201);
    }

    public function cancelPledge(Request $request, Giving $giving, Authorizer $authz, string $id): JsonResponse
    {
        $me = $this->me($request);
        $reason = (string) $request->validate(['reason' => 'required|string|max:255'])['reason'];
        $p = Pledge::query()->where('church_id', $me->church_id)->whereIn('unit_id', $authz->reach($me, 'giving.view'))->with('unit')->findOrFail($id);
        $giving->cancelPledge($me, $p, $reason);

        return response()->json(['ok' => true]);
    }

    // ---- Funds ------------------------------------------------------------------------------------------------------

    public function saveFund(Request $request, Giving $giving, ?string $id = null): JsonResponse
    {
        $me = $this->me($request);
        $d = $request->validate(['name' => 'required|string|max:80', 'kind' => 'required|string|max:12', 'is_active' => 'nullable|boolean']);
        $fund = $id ? GivingFund::query()->where('church_id', $me->church_id)->findOrFail($id) : null;

        return response()->json(['id' => $giving->saveFund($me, $fund, $d['name'], $d['kind'], $d['is_active'] ?? true)->id], $id ? 200 : 201);
    }

    public function usualFunds(Request $request, Giving $giving): JsonResponse
    {
        return response()->json(['added' => $giving->addUsualFunds($this->me($request))]);
    }

    // ---- Statement and totals ---------------------------------------------------------------------------------------

    public function statement(Request $request, Giving $giving, string $member): JsonResponse
    {
        $me = $this->me($request);
        $year = (int) $request->validate(['year' => 'required|integer|min:2000|max:2100'])['year'];
        $m = Member::query()->where('church_id', $me->church_id)->with('unit')->findOrFail($member);
        $s = $giving->statement($me, $m, $year);
        $s['gifts'] = $s['gifts']->map(fn (Gift $g) => ['given_on' => $g->given_on->toDateString(), 'fund' => $g->fund->name, 'amount_minor' => $g->amount_minor,
            'method' => Gift::LABELS[$g->method] ?? $g->method, 'receipt_no' => $g->receipt_no, 'reversal' => $g->reverses_id !== null])->values();
        $s['church'] = Church::query()->whereKey($me->church_id)->value('name');

        return response()->json($s);
    }

    public function totals(Request $request, Giving $giving): JsonResponse
    {
        $me = $this->me($request);
        $f = $request->validate(['from' => 'required|date', 'to' => 'required|date|after_or_equal:from', 'unit_id' => 'nullable|uuid']);
        abort_unless(app(Authorizer::class)->holdsAnywhere($me, 'giving.view'), 403, 'You may not see giving.');

        return response()->json(['rows' => $giving->totals($me, $f['from'], $f['to'], ($f['unit_id'] ?? null) ? $this->unit($request, $f['unit_id']) : null),
            'currency' => (string) (Church::query()->whereKey($me->church_id)->value('currency') ?: 'GHS')]);
    }

    // ---- Helpers ----------------------------------------------------------------------------------------------------

    /** @param array<string, mixed> $f */
    private function filtered(Builder $q, array $f): Builder
    {
        return $q->when($f['from'] ?? null, fn ($q, $v) => $q->where('given_on', '>=', $v))->when($f['to'] ?? null, fn ($q, $v) => $q->where('given_on', '<=', $v))
            ->when($f['fund_id'] ?? null, fn ($q, $v) => $q->where('fund_id', $v))->when($f['unit_id'] ?? null, fn ($q, $v) => $q->where('unit_id', $v))
            ->when($f['method'] ?? null, fn ($q, $v) => $q->where('method', $v))->when($f['member_id'] ?? null, fn ($q, $v) => $q->where('member_id', $v))
            ->when($f['project_id'] ?? null, fn ($q, $v) => $q->where('project_id', $v))
            ->when($f['q'] ?? null, function ($q, $v) {
                $like = '%'.addcslashes($v, '%_\\').'%';
                $q->where(fn ($w) => $w->where('receipt_no', 'ilike', $like)->orWhere('reference', 'ilike', $like)->orWhere('giver_name', 'ilike', $like)
                    ->orWhereHas('member', fn ($m) => $m->whereRaw("concat(first_name, ' ', last_name) ilike ?", [$like])));
            });
    }

    private function findCount(Request $request, string $id): OfferingCount
    {
        $me = $this->me($request);
        $authz = app(Authorizer::class);
        $places = array_unique([...$authz->reach($me, 'giving.view'), ...$authz->reach($me, 'giving.record')]);

        return OfferingCount::query()->where('church_id', $me->church_id)->whereIn('unit_id', $places)->with('unit', 'counter:id,name', 'confirmer:id,name')->findOrFail($id);
    }

    /** @return array<string, mixed> */
    private function countRow(OfferingCount $c, string $meId): array
    {
        $record = app(Authorizer::class)->reach(request()->user(), 'giving.record');

        return ['id' => $c->id, 'number' => $c->number, 'unit' => ['id' => $c->unit_id, 'name' => $c->unit?->name], 'counted_on' => $c->counted_on->toDateString(), 'service' => $c->service,
            'currency' => $c->currency, 'notes_coins' => $c->notes_coins, 'lines' => $c->lines, 'total_minor' => $c->total_minor, 'status' => $c->status,
            'counted_by' => $c->counter?->name, 'confirmed_by' => $c->confirmer?->name, 'confirmed_at' => $c->confirmed_at?->toIso8601String(), 'note' => $c->note,
            'cancel_reason' => $c->cancel_reason, 'can_edit' => $c->status === 'open' && in_array($c->unit_id, $record, true),
            'can_confirm' => $c->status === 'open' && $c->counted_by !== $meId && in_array($c->unit_id, $record, true)];
    }

    /** @return array<string, mixed> */
    private static function row(Gift $g): array
    {
        return ['project' => $g->project ? ['id' => $g->project_id, 'name' => $g->project->name, 'number' => $g->project->number] : null, 'id' => $g->id, 'given_on' => $g->given_on->toDateString(), 'giver' => $g->count_id ? 'Offering count' : $g->giverName(),
            'member' => $g->member ? ['id' => $g->member_id, 'name' => $g->member->name(), 'number' => $g->member->reference()] : null,
            'fund' => ['id' => $g->fund_id, 'name' => $g->fund?->name], 'unit' => ['id' => $g->unit_id, 'name' => $g->unit?->name],
            'amount_minor' => $g->amount_minor, 'currency' => $g->currency, 'method' => $g->method, 'reference' => $g->reference, 'receipt_no' => $g->receipt_no,
            'note' => $g->note, 'reverses_id' => $g->reverses_id, 'count_id' => $g->count_id, 'pledge_id' => $g->pledge_id, 'by' => $g->recorder?->name];
    }
}
