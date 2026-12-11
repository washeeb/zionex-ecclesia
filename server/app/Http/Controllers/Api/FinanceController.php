<?php

namespace App\Http\Controllers\Api;

use App\Domain\Giving\Finance;
use App\Models\Church;
use App\Models\ChurchUnit;
use App\Models\FinanceCategory;
use App\Models\FinanceEntry;
use App\Models\FinanceSetting;
use App\Models\Gift;
use App\Models\MoneyAccount;
use App\Models\Remittance;
use App\Security\Authorizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Church accounts (part 7b): money accounts, the cash book, approvals, budgets, remittances, income and expenditure. */
final class FinanceController
{
    use Concerns;

    public function options(Request $request, Finance $finance, Authorizer $authz): JsonResponse
    {
        $me = $this->me($request);
        $see = $authz->reach($me, 'finance.view');
        $manage = $authz->reach($me, 'finance.manage');
        abort_if($see === [] && $manage === [], 403, 'You may not see the accounts.');
        $places = fn (array $ids) => ChurchUnit::query()->where('church_id', $me->church_id)->where('is_active', true)->whereIn('id', $ids)
            ->orderByRaw("case level when 'head_office' then 0 when 'area' then 1 when 'district' then 2 else 3 end")->orderBy('name')->get(['id', 'name', 'level', 'parent_id']);
        $accounts = MoneyAccount::query()->where('church_id', $me->church_id)->whereIn('unit_id', array_unique([...$see, ...$manage]))->with('unit:id,name')
            ->orderByDesc('is_active')->orderBy('name')->get();
        $balances = $finance->balances($accounts->pluck('id')->all());
        $s = $finance->settings($me->church_id);

        return response()->json([
            'currency' => (string) (Church::query()->whereKey($me->church_id)->value('currency') ?: 'GHS'),
            'categories' => FinanceCategory::query()->where('church_id', $me->church_id)->orderBy('kind')->orderBy('sort')->orderBy('name')->get(['id', 'name', 'kind', 'is_active']),
            'accounts' => $accounts->map(fn (MoneyAccount $a) => ['id' => $a->id, 'name' => $a->name, 'kind' => $a->kind, 'provider' => $a->provider,
                'number_end' => $a->number_end, 'is_active' => $a->is_active, 'unit' => ['id' => $a->unit_id, 'name' => $a->unit?->name],
                'balance_minor' => $balances[$a->id] ?? 0, 'can_manage' => in_array($a->unit_id, $manage, true)]),
            'account_kinds' => MoneyAccount::KINDS, 'methods' => Gift::METHODS, 'kinds' => FinanceEntry::KINDS,
            'see_at' => $places($see), 'manage_at' => $places($manage), 'can_keep_rules' => $authz->allows($me, 'finance.manage'),
            'settings' => ['approval_over_minor' => $s->approval_over_minor, 'remit_percent' => $s->remit_percent, 'remit_to' => $s->remit_to],
            'remit_to' => FinanceSetting::REMIT_TO,
        ]);
    }

    public function index(Request $request, Finance $finance, Authorizer $authz): JsonResponse
    {
        $me = $this->me($request);
        $f = $request->validate(['status' => 'nullable|in:posted,waiting,rejected', 'account_id' => 'nullable|uuid', 'kind' => 'nullable|string|max:12',
            'category_id' => 'nullable|uuid', 'from' => 'nullable|date', 'to' => 'nullable|date', 'q' => 'nullable|string|max:100',
            'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:200', 'all' => 'nullable|boolean', 'project_id' => 'nullable|uuid']);
        $query = $finance->visible($me)->where('status', $f['status'] ?? 'posted')
            ->when($f['project_id'] ?? null, fn ($q, $v) => $q->where('project_id', $v))
            ->when($f['account_id'] ?? null, fn ($q, $v) => $q->where('money_account_id', $v))->when($f['kind'] ?? null, fn ($q, $v) => $q->where('kind', $v))
            ->when($f['category_id'] ?? null, fn ($q, $v) => $q->where('category_id', $v))
            ->when($f['from'] ?? null, fn ($q, $v) => $q->where('on', '>=', $v))->when($f['to'] ?? null, fn ($q, $v) => $q->where('on', '<=', $v))
            ->when($f['q'] ?? null, function ($q, $v) {
                $like = '%'.addcslashes($v, '%_\\').'%';
                $q->where(fn ($w) => $w->where('party', 'ilike', $like)->orWhere('voucher_no', 'ilike', $like)->orWhere('reference', 'ilike', $like)->orWhere('note', 'ilike', $like));
            });
        $total = (clone $query)->count();
        $sum = (int) (clone $query)->sum('amount_minor');
        $per = ($f['all'] ?? false) ? 5000 : ($f['per_page'] ?? 50);
        $page = ($f['all'] ?? false) ? 1 : ($f['page'] ?? 1);
        $manage = $authz->reach($me, 'finance.manage');
        $approve = $authz->reach($me, 'finance.approve');
        $reversed = FinanceEntry::query()->whereNotNull('reverses_id')->pluck('reverses_id')->flip();
        $rows = $query->with('account:id,name', 'category:id,name', 'unit:id,name', 'enterer:id,name', 'decider:id,name', 'project:id,name,number')
            ->orderByDesc('on')->orderByDesc('created_at')->offset(($page - 1) * $per)->limit($per)->get();

        return response()->json(['rows' => $rows->map(fn (FinanceEntry $e) => self::row($e) + [
            'can_reverse' => $e->status === 'posted' && $e->reverses_id === null && ! isset($reversed[$e->id]) && ! in_array($e->kind, ['remit_out', 'remit_in'], true)
                && in_array($e->unit_id, $manage, true),
            'can_decide' => $e->status === 'waiting' && $e->entered_by !== $me->id && in_array($e->unit_id, $approve, true)]),
            'total' => $total, 'sum_minor' => $sum, 'page' => $page, 'per_page' => $per]);
    }

    public function store(Request $request, Finance $finance): JsonResponse
    {
        $d = $request->validate(['money_account_id' => 'required|uuid', 'kind' => 'required|in:income,expense,giving', 'category_id' => 'nullable|uuid',
            'amount_minor' => 'required|integer|min:1', 'on' => 'required|date', 'party' => 'nullable|string|max:120', 'reference' => 'nullable|string|max:60',
            'note' => 'nullable|string|max:255', 'project_id' => 'nullable|uuid']);
        $e = $finance->record($this->me($request), $d);

        return response()->json(['id' => $e->id, 'status' => $e->status], 201);
    }

    public function transfer(Request $request, Finance $finance): JsonResponse
    {
        $d = $request->validate(['from_id' => 'required|uuid', 'to_id' => 'required|uuid', 'amount_minor' => 'required|integer|min:1', 'on' => 'required|date',
            'note' => 'nullable|string|max:255']);

        return response()->json(['pair_id' => $finance->transfer($this->me($request), $d['from_id'], $d['to_id'], $d['amount_minor'], $d['on'], $d['note'] ?? null)], 201);
    }

    public function approve(Request $request, Finance $finance, string $id): JsonResponse
    {
        return response()->json(self::row($finance->approve($this->me($request), $this->entry($request, $finance, $id))));
    }

    public function reject(Request $request, Finance $finance, string $id): JsonResponse
    {
        $reason = (string) $request->validate(['reason' => 'required|string|max:255'])['reason'];

        return response()->json(self::row($finance->reject($this->me($request), $this->entry($request, $finance, $id), $reason)));
    }

    public function reverse(Request $request, Finance $finance, string $id): JsonResponse
    {
        $reason = (string) $request->validate(['reason' => 'required|string|max:255'])['reason'];
        $finance->reverse($this->me($request), $this->entry($request, $finance, $id), $reason);

        return response()->json(['ok' => true]);
    }

    // ---- Accounts, rules, categories ------------------------------------------------------------------------------

    public function saveAccount(Request $request, Finance $finance, ?string $id = null): JsonResponse
    {
        $me = $this->me($request);
        $d = $request->validate(['unit_id' => 'required|uuid', 'name' => 'required|string|max:80', 'kind' => 'required|in:cash,bank,momo',
            'provider' => 'nullable|string|max:80', 'number_end' => 'nullable|string|max:20', 'is_active' => 'nullable|boolean']);
        $a = $id ? MoneyAccount::query()->where('church_id', $me->church_id)->findOrFail($id) : null;

        return response()->json(['id' => $finance->saveAccount($me, $a, $this->unit($request, $d['unit_id']), $d)->id], $id ? 200 : 201);
    }

    public function saveSettings(Request $request, Finance $finance): JsonResponse
    {
        $d = $request->validate(['approval_over_minor' => 'required|integer|min:0', 'remit_percent' => 'nullable|numeric', 'remit_to' => 'nullable|string|max:12']);
        $finance->saveSettings($this->me($request), $d);

        return response()->json(['ok' => true]);
    }

    public function saveCategory(Request $request, Finance $finance, ?string $id = null): JsonResponse
    {
        $me = $this->me($request);
        $d = $request->validate(['name' => 'required|string|max:80', 'kind' => 'required|in:income,expense', 'is_active' => 'nullable|boolean']);
        $c = $id ? FinanceCategory::query()->where('church_id', $me->church_id)->findOrFail($id) : null;

        return response()->json(['id' => $finance->saveCategory($me, $c, $d['name'], $d['kind'], $d['is_active'] ?? true)->id], $id ? 200 : 201);
    }

    public function usualCategories(Request $request, Finance $finance): JsonResponse
    {
        return response()->json(['added' => $finance->addUsualCategories($this->me($request))]);
    }

    // ---- Budgets and the report ------------------------------------------------------------------------------------

    public function budget(Request $request, Finance $finance): JsonResponse
    {
        $f = $request->validate(['unit_id' => 'required|uuid', 'year' => 'required|integer|min:2000|max:2100']);
        $at = $this->unit($request, $f['unit_id']);

        return response()->json(['rows' => $finance->budgetReport($this->me($request), $at, (int) $f['year']),
            'can_manage' => app(Authorizer::class)->allows($this->me($request), 'finance.manage', $at)]);
    }

    public function saveBudget(Request $request, Finance $finance): JsonResponse
    {
        $d = $request->validate(['unit_id' => 'required|uuid', 'year' => 'required|integer|min:2000|max:2100', 'amounts' => 'present|array',
            'amounts.*' => 'integer|min:0']);

        return response()->json(['changed' => $finance->saveBudget($this->me($request), $this->unit($request, $d['unit_id']), (int) $d['year'], $d['amounts'])]);
    }

    public function statement(Request $request, Finance $finance): JsonResponse
    {
        $f = $request->validate(['unit_id' => 'required|uuid', 'from' => 'required|date', 'to' => 'required|date|after_or_equal:from']);

        return response()->json($finance->statement($this->me($request), $this->unit($request, $f['unit_id']), $f['from'], $f['to']));
    }

    // ---- Remittances -----------------------------------------------------------------------------------------------

    public function remittances(Request $request, Authorizer $authz): JsonResponse
    {
        $me = $this->me($request);
        $f = $request->validate(['status' => 'nullable|in:sent,received,withdrawn', 'period' => 'nullable|string|size:7', 'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:200']);
        $see = $authz->reach($me, 'finance.view');
        $manage = $authz->reach($me, 'finance.manage');
        $query = Remittance::query()->where('church_id', $me->church_id)->where(fn ($q) => $q->whereIn('from_unit_id', $see)->orWhereIn('to_unit_id', $see))
            ->when($f['status'] ?? null, fn ($q, $v) => $q->where('status', $v))->when($f['period'] ?? null, fn ($q, $v) => $q->where('period', $v));
        $total = (clone $query)->count();
        $per = $f['per_page'] ?? 50;
        $page = $f['page'] ?? 1;
        $rows = $query->with('fromUnit:id,name', 'toUnit:id,name', 'sender:id,name', 'receiver:id,name')->orderByDesc('sent_on')->orderByDesc('created_at')
            ->offset(($page - 1) * $per)->limit($per)->get();

        return response()->json(['rows' => $rows->map(fn (Remittance $r) => ['id' => $r->id, 'number' => $r->number, 'from' => ['id' => $r->from_unit_id, 'name' => $r->fromUnit?->name],
            'to' => ['id' => $r->to_unit_id, 'name' => $r->toUnit?->name], 'period' => $r->period, 'amount_minor' => $r->amount_minor, 'currency' => $r->currency,
            'sent_on' => $r->sent_on->toDateString(), 'method' => $r->method, 'reference' => $r->reference, 'note' => $r->note, 'status' => $r->status,
            'sent_by' => $r->sender?->name, 'received_by' => $r->receiver?->name, 'received_at' => $r->received_at?->toIso8601String(), 'withdraw_reason' => $r->withdraw_reason,
            'can_receive' => $r->status === 'sent' && in_array($r->to_unit_id, $manage, true),
            'can_withdraw' => $r->status === 'sent' && in_array($r->from_unit_id, $manage, true)]), 'total' => $total, 'page' => $page, 'per_page' => $per]);
    }

    /** Where a place sends and what it owes for a month by the church's rule. */
    public function remitDue(Request $request, Finance $finance): JsonResponse
    {
        $f = $request->validate(['unit_id' => 'required|uuid', 'period' => 'required|string|size:7']);
        $from = $this->unit($request, $f['unit_id']);
        abort_unless($finance->maySee($this->me($request), $from), 403, 'You may not see the accounts there.');
        $to = $finance->remitTarget($from);
        $lineage = collect(app(Authorizer::class)->lineage($from))->slice(1)->values()->all();

        return response()->json(['due_minor' => $finance->due($from, $f['period']), 'to' => $to ? ['id' => $to->id, 'name' => $to->name] : null,
            'above' => ChurchUnit::query()->whereIn('id', $lineage)->get(['id', 'name', 'level'])->sortBy(fn ($u) => array_search($u->id, $lineage, true))->values()]);
    }

    public function sendRemittance(Request $request, Finance $finance): JsonResponse
    {
        $d = $request->validate(['from_account_id' => 'required|uuid', 'to_unit_id' => 'required|uuid', 'period' => 'required|string|size:7',
            'amount_minor' => 'required|integer|min:1', 'sent_on' => 'required|date', 'method' => 'required|string|max:8', 'reference' => 'nullable|string|max:60',
            'note' => 'nullable|string|max:255']);
        $account = MoneyAccount::query()->where('church_id', $this->me($request)->church_id)->findOrFail($d['from_account_id']);

        return response()->json(['id' => $finance->sendRemittance($this->me($request), $account, $d)->id], 201);
    }

    public function receiveRemittance(Request $request, Finance $finance, string $id): JsonResponse
    {
        $account = (string) $request->validate(['account_id' => 'required|uuid'])['account_id'];
        $finance->receiveRemittance($this->me($request), $this->remittance($request, $id), $account);

        return response()->json(['ok' => true]);
    }

    public function withdrawRemittance(Request $request, Finance $finance, string $id): JsonResponse
    {
        $reason = (string) $request->validate(['reason' => 'required|string|max:255'])['reason'];
        $finance->withdrawRemittance($this->me($request), $this->remittance($request, $id), $reason);

        return response()->json(['ok' => true]);
    }

    // ---- Helpers ---------------------------------------------------------------------------------------------------

    private function entry(Request $request, Finance $finance, string $id): FinanceEntry
    {
        return $finance->visible($this->me($request))->with('unit', 'account')->findOrFail($id);
    }

    private function remittance(Request $request, string $id): Remittance
    {
        $me = $this->me($request);
        $see = app(Authorizer::class)->reach($me, 'finance.view');

        return Remittance::query()->where('church_id', $me->church_id)->where(fn ($q) => $q->whereIn('from_unit_id', $see)->orWhereIn('to_unit_id', $see))
            ->with('fromUnit', 'toUnit')->findOrFail($id);
    }

    /** @return array<string, mixed> */
    private static function row(FinanceEntry $e): array
    {
        return ['id' => $e->id, 'voucher_no' => $e->voucher_no, 'project' => $e->project ? ['id' => $e->project_id, 'name' => $e->project->name, 'number' => $e->project->number] : null, 'on' => $e->on->toDateString(), 'kind' => $e->kind, 'account' => ['id' => $e->money_account_id, 'name' => $e->account?->name],
            'category' => $e->category ? ['id' => $e->category_id, 'name' => $e->category->name] : null, 'unit' => ['id' => $e->unit_id, 'name' => $e->unit?->name],
            'amount_minor' => $e->amount_minor, 'currency' => $e->currency, 'party' => $e->party, 'reference' => $e->reference, 'note' => $e->note,
            'status' => $e->status, 'reverses_id' => $e->reverses_id, 'pair_id' => $e->pair_id, 'remittance_id' => $e->remittance_id,
            'by' => $e->enterer?->name, 'decided_by' => $e->decider?->name, 'reject_reason' => $e->reject_reason];
    }
}
