<?php

namespace App\Domain\Giving;

use App\Domain\Projects\Projects;
use App\Models\Budget;
use App\Models\Church;
use App\Models\ChurchUnit;
use App\Models\FinanceCategory;
use App\Models\FinanceEntry;
use App\Models\FinanceSetting;
use App\Models\Gift;
use App\Models\MoneyAccount;
use App\Models\Remittance;
use App\Models\User;
use App\Security\Authorizer;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use ZionEX\Platform\Audit\Recorder;

/**
 * Church accounts (part 7b, in the giving paid extra).
 *  - finance.manage at a place: its money accounts, cash book entries (income, expenses, giving banked, transfers),
 *    budgets, and remittances it sends or receives. Church-wide: the categories and the money rules.
 *  - finance.approve at a place: approve or turn down expenses waiting there; never one's own.
 *  - finance.view at a place: see all of that there and below, and the reports.
 * An entry is posted and never changed; a mistake is reversed by one of the opposite amount. Only posted entries
 * count. An expense above the church's limit waits for approval (a limit of 0: every expense waits).
 */
final class Finance
{
    public function __construct(private readonly Recorder $recorder, private readonly Authorizer $authz) {}

    // ---- Rules and categories ---------------------------------------------------------------------------------------

    public function settings(string $churchId): FinanceSetting
    {
        return FinanceSetting::query()->find($churchId) ?? new FinanceSetting(['church_id' => $churchId]);
    }

    /** @param array<string, mixed> $d approval_over_minor, remit_percent, remit_to */
    public function saveSettings(User $by, array $d): FinanceSetting
    {
        $this->mustWide($by);
        $s = $this->settings($by->church_id);
        $over = (int) ($d['approval_over_minor'] ?? 0);
        $pct = filled($d['remit_percent'] ?? null) ? (float) $d['remit_percent'] : null;
        $to = filled($d['remit_to'] ?? null) ? (string) $d['remit_to'] : null;
        if ($over < 0) {
            throw new GivingException('The approval limit cannot be below zero.');
        }
        if ($pct !== null && ($pct <= 0 || $pct > 100)) {
            throw new GivingException('The share sent up is from 0.01 to 100 per cent.');
        }
        if (($pct === null) !== ($to === null) || ($to !== null && ! isset(FinanceSetting::REMIT_TO[$to]))) {
            throw new GivingException('Give both the share sent up and where it goes, or neither.');
        }
        $s->fill(['approval_over_minor' => $over, 'remit_percent' => $pct, 'remit_to' => $to]);

        return $this->recorder->transaction(fn () => $this->recorder->save($by->actor(), $s, 'finance_settings.changed'));
    }

    public function saveCategory(User $by, ?FinanceCategory $c, string $name, string $kind, bool $open = true): FinanceCategory
    {
        $this->mustWide($by);
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 80) {
            throw new GivingException('Give the category a name (up to 80 characters).');
        }
        if (! in_array($kind, ['income', 'expense'], true) || ($c && $c->kind !== $kind)) {
            throw new GivingException('A category is for income or for expenses, and stays so.');
        }
        $clash = FinanceCategory::query()->where('church_id', $by->church_id)->where('kind', $kind)->whereRaw('lower(name) = ?', [mb_strtolower($name)])
            ->when($c, fn ($q) => $q->whereKeyNot($c->id))->exists();
        if ($clash) {
            throw new GivingException("There is already a category called {$name}.");
        }
        $c ??= new FinanceCategory(['church_id' => $by->church_id, 'kind' => $kind,
            'sort' => FinanceCategory::query()->where('church_id', $by->church_id)->where('kind', $kind)->count()]);
        $c->fill(['name' => $name, 'is_active' => $open]);

        return $this->recorder->transaction(fn () => $this->recorder->save($by->actor(), $c, $c->exists ? 'finance_category.changed' : 'finance_category.added'));
    }

    /** Adds the usual categories the church does not have yet. @return int how many */
    public function addUsualCategories(User $by): int
    {
        $this->mustWide($by);
        $n = 0;
        foreach (FinanceCategory::USUAL as $kind => $names) {
            $have = FinanceCategory::query()->where('church_id', $by->church_id)->where('kind', $kind)->pluck('name')->map(fn ($x) => mb_strtolower($x))->all();
            foreach ($names as $name) {
                if (! in_array(mb_strtolower($name), $have, true)) {
                    $this->saveCategory($by, null, $name, $kind);
                    $n++;
                }
            }
        }

        return $n;
    }

    // ---- Money accounts ---------------------------------------------------------------------------------------------

    /** @param array<string, mixed> $d name, kind, provider, number_end, is_active */
    public function saveAccount(User $by, ?MoneyAccount $a, ChurchUnit $at, array $d): MoneyAccount
    {
        $this->mustManage($by, $at);
        $name = trim((string) ($d['name'] ?? ''));
        $kind = (string) ($d['kind'] ?? 'cash');
        if ($name === '' || mb_strlen($name) > 80) {
            throw new GivingException('Give the account a name (up to 80 characters), such as Cash box or GCB current account.');
        }
        if (! isset(MoneyAccount::KINDS[$kind])) {
            throw new GivingException('Choose a cash box, bank account or mobile-money wallet.');
        }
        // Only the last four digits are kept, to tell accounts apart: the full number is not needed and not stored.
        $end = substr((string) preg_replace('/\D/', '', (string) ($d['number_end'] ?? '')), -4) ?: null;
        if ($a && $a->unit_id !== $at->id) {
            throw new GivingException('An account stays at its place.');
        }
        $a ??= new MoneyAccount(['church_id' => $by->church_id, 'unit_id' => $at->id]);
        if (MoneyAccount::query()->where('unit_id', $at->id)->whereRaw('lower(name) = ?', [mb_strtolower($name)])->when($a->exists, fn ($q) => $q->whereKeyNot($a->id))->exists()) {
            throw new GivingException("{$at->name} already has an account called {$name}.");
        }
        $a->fill(['name' => $name, 'kind' => $kind, 'provider' => trim((string) ($d['provider'] ?? '')) ?: null, 'number_end' => $end,
            'is_active' => (bool) ($d['is_active'] ?? true)]);

        return $this->recorder->transaction(fn () => $this->recorder->save($by->actor(), $a, $a->exists ? 'money_account.changed' : 'money_account.added'));
    }

    /** Posted balance per account id. @param list<string> $ids @return array<string, int> */
    public function balances(array $ids, ?string $upTo = null): array
    {
        return FinanceEntry::query()->whereIn('money_account_id', $ids)->where('status', 'posted')->when($upTo, fn ($q, $d) => $q->where('on', '<=', $d))
            ->groupBy('money_account_id')->selectRaw('money_account_id, sum(amount_minor) as total')->pluck('total', 'money_account_id')
            ->map(fn ($v) => (int) $v)->all();
    }

    // ---- The cash book ----------------------------------------------------------------------------------------------

    /**
     * Income, an expense, or giving banked (counted giving put into an account: in the account's balance, but not
     * income twice in the reports, which count the gifts themselves).
     *
     * @param  array<string, mixed>  $d  money_account_id, kind, category_id, amount_minor, on, party, reference, note
     */
    public function record(User $by, array $d): FinanceEntry
    {
        $account = $this->account($by, (string) ($d['money_account_id'] ?? ''));
        $kind = (string) ($d['kind'] ?? '');
        if (! in_array($kind, ['income', 'expense', 'giving'], true)) {
            throw new GivingException('Choose income, an expense or giving banked.');
        }
        $category = null;
        if ($kind !== 'giving') {
            $category = FinanceCategory::query()->where('church_id', $by->church_id)->where('kind', $kind)->where('is_active', true)->find($d['category_id'] ?? null);
            if (! $category) {
                throw new GivingException('Choose what the '.($kind === 'income' ? 'income is from' : 'money was spent on').'.');
            }
        }
        $amount = $this->amount($d['amount_minor'] ?? 0);
        $on = ($d['records_reach'] ?? false) ? $this->dayWithinRecords((string) ($d['on'] ?? today()->toDateString()), $account)
            : $this->day((string) ($d['on'] ?? today()->toDateString()));
        if ($kind === 'giving' && filled($d['project_id'] ?? null)) {
            throw new GivingException('Giving banked is not linked to a project: record the gifts themselves towards it.');
        }
        $project = app(Projects::class)->forMoney($d['project_id'] ?? null, $account->unit); // part 8b
        $waits = $kind === 'expense' && $amount > $this->settings($by->church_id)->approval_over_minor;
        if ($kind === 'expense' && ! $waits) {
            $this->mustHold($account, $amount);
        }

        $entry = new FinanceEntry(['church_id' => $by->church_id, 'unit_id' => $account->unit_id, 'money_account_id' => $account->id, 'kind' => $kind,
            'category_id' => $category?->id, 'amount_minor' => $kind === 'expense' ? -$amount : $amount, 'currency' => $this->currency($by->church_id), 'on' => $on,
            'party' => trim((string) ($d['party'] ?? '')) ?: null, 'reference' => trim((string) ($d['reference'] ?? '')) ?: null,
            'note' => trim((string) ($d['note'] ?? '')) ?: null, 'status' => $waits ? 'waiting' : 'posted', 'entered_by' => $by->id, 'project_id' => $project?->id]);

        return $this->recorder->transaction(fn () => $this->recorder->save($by->actor(), $entry, $waits ? 'finance_entry.awaiting_approval' : 'finance_entry.posted'));
    }

    /** Money moved between two accounts the person keeps (cash box to bank, say): two entries that pair. */
    public function transfer(User $by, string $fromId, string $toId, int $amountMinor, string $on, ?string $note): string
    {
        $from = $this->account($by, $fromId);
        $to = $this->account($by, $toId);
        if ($from->id === $to->id) {
            throw new GivingException('Choose two different accounts.');
        }
        $amount = $this->amount($amountMinor);
        $day = $this->day($on);
        $this->mustHold($from, $amount);
        $pair = (string) Str::uuid7();
        $currency = $this->currency($by->church_id);
        $this->recorder->transaction(function () use ($by, $from, $to, $amount, $day, $note, $pair, $currency) {
            foreach ([[$from, -$amount, $to->name], [$to, $amount, $from->name]] as [$acc, $amt, $other]) {
                $this->recorder->save($by->actor(), new FinanceEntry(['church_id' => $by->church_id, 'unit_id' => $acc->unit_id, 'money_account_id' => $acc->id,
                    'kind' => 'transfer', 'amount_minor' => $amt, 'currency' => $currency, 'on' => $day, 'party' => $other, 'note' => $note ?: null,
                    'pair_id' => $pair, 'entered_by' => $by->id]), 'finance_entry.posted');
            }
        });

        return $pair;
    }

    /** A second person approves an expense waiting at a place where they approve: it is posted. */
    public function approve(User $by, FinanceEntry $e): FinanceEntry
    {
        $this->mustDecide($by, $e);
        $this->mustHold($e->account, -$e->amount_minor);
        $e->fill(['status' => 'posted', 'decided_by' => $by->id, 'decided_at' => now()]);

        return $this->recorder->transaction(fn () => $this->recorder->save($by->actor(), $e, 'finance_entry.approved'));
    }

    public function reject(User $by, FinanceEntry $e, string $reason): FinanceEntry
    {
        $this->mustDecide($by, $e);
        if (mb_strlen(trim($reason)) < 3) {
            throw new GivingException('Say why it is turned down.');
        }
        $e->fill(['status' => 'rejected', 'decided_by' => $by->id, 'decided_at' => now(), 'reject_reason' => mb_substr(trim($reason), 0, 255)]);

        return $this->recorder->transaction(fn () => $this->recorder->save($by->actor(), $e, 'finance_entry.rejected', trim($reason)));
    }

    /** A posted entry undone by one of the opposite amount (both sides, for a transfer). */
    public function reverse(User $by, FinanceEntry $e, string $reason): void
    {
        $this->mustManage($by, $e->unit);
        if ($e->status !== 'posted' || $e->reverses_id !== null || in_array($e->kind, ['remit_out', 'remit_in'], true)) {
            throw new GivingException(in_array($e->kind, ['remit_out', 'remit_in'], true) ? 'A remittance is withdrawn on the Remittances page.' : 'Only a posted entry can be reversed.');
        }
        if (mb_strlen(trim($reason)) < 3) {
            throw new GivingException('Say why it is reversed.');
        }
        $sides = $e->pair_id ? FinanceEntry::query()->where('pair_id', $e->pair_id)->whereNull('reverses_id')->get() : collect([$e]);
        foreach ($sides as $side) {
            $this->mustManage($by, $side->unit);
        }
        $this->recorder->transaction(function () use ($by, $sides, $reason) {
            $pair = $sides->count() > 1 ? (string) Str::uuid7() : null;
            foreach ($sides as $side) {
                if (FinanceEntry::query()->where('reverses_id', $side->id)->lockForUpdate()->exists()) {
                    throw new GivingException('It is already reversed.');
                }
                $this->recorder->save($by->actor(), new FinanceEntry(['church_id' => $side->church_id, 'unit_id' => $side->unit_id, 'money_account_id' => $side->money_account_id,
                    'kind' => $side->kind, 'category_id' => $side->category_id, 'amount_minor' => -$side->amount_minor, 'currency' => $side->currency,
                    'on' => today()->toDateString(), 'party' => $side->party, 'reference' => $side->reference, 'note' => mb_substr(trim($reason), 0, 255),
                    'pair_id' => $pair, 'reverses_id' => $side->id, 'entered_by' => $by->id, 'project_id' => $side->project_id]), 'finance_entry.reversed', trim($reason));
            }
        });
    }

    /** Cash book entries at the places where the person sees the accounts. */
    public function visible(User $me): Builder
    {
        return FinanceEntry::query()->where('church_id', $me->church_id)->whereIn('unit_id', $this->authz->reach($me, 'finance.view'));
    }

    // ---- Budgets ----------------------------------------------------------------------------------------------------

    /** @param array<string, int> $amounts category id => minor units (0 takes the line away) */
    public function saveBudget(User $by, ChurchUnit $at, int $year, array $amounts): int
    {
        $this->mustManage($by, $at);
        if ($year < 2000 || $year > 2100) {
            throw new GivingException('Choose the year.');
        }
        $cats = FinanceCategory::query()->where('church_id', $by->church_id)->whereIn('id', array_keys($amounts))->pluck('id')->all();

        return $this->recorder->transaction(function () use ($by, $at, $year, $amounts, $cats) {
            $n = 0;
            foreach ($cats as $cat) {
                $amount = max(0, (int) $amounts[$cat]);
                $b = Budget::query()->where('unit_id', $at->id)->where('year', $year)->where('category_id', $cat)->first();
                if ($b && $amount === 0) {
                    $this->recorder->save($by->actor(), $b->fill(['amount_minor' => 0]), 'budget.changed');
                } elseif ($amount > 0 && (! $b || $b->amount_minor !== $amount)) {
                    $b ??= new Budget(['church_id' => $by->church_id, 'unit_id' => $at->id, 'year' => $year, 'category_id' => $cat]);
                    $this->recorder->save($by->actor(), $b->fill(['amount_minor' => $amount]), $b->exists ? 'budget.changed' : 'budget.set');
                } else {
                    continue;
                }
                $n++;
            }

            return $n;
        });
    }

    /** Budget against what actually came in or went out at the place that year, per category. */
    public function budgetReport(User $me, ChurchUnit $at, int $year): array
    {
        $this->mustSee($me, $at);
        $budget = Budget::query()->where('unit_id', $at->id)->where('year', $year)->pluck('amount_minor', 'category_id');
        $actual = FinanceEntry::query()->where('unit_id', $at->id)->where('status', 'posted')->whereYear('on', $year)->whereNotNull('category_id')
            ->groupBy('category_id')->selectRaw('category_id, sum(amount_minor) as total')->pluck('total', 'category_id');

        return FinanceCategory::query()->where('church_id', $me->church_id)->orderBy('kind')->orderBy('sort')->orderBy('name')->get()
            ->filter(fn ($c) => $c->is_active || isset($budget[$c->id]) || isset($actual[$c->id]))
            ->map(fn (FinanceCategory $c) => ['id' => $c->id, 'name' => $c->name, 'kind' => $c->kind, 'budget_minor' => (int) ($budget[$c->id] ?? 0),
                'actual_minor' => abs((int) ($actual[$c->id] ?? 0))])->values()->all();
    }

    // ---- Remittances ------------------------------------------------------------------------------------------------

    /** Where a place sends its remittance, by the church's rule (or null when the church has none). */
    public function remitTarget(ChurchUnit $from): ?ChurchUnit
    {
        $rule = $this->settings($from->church_id)->remit_to;
        if (! $rule || $from->parent_id === null) {
            return null;
        }
        if ($rule === 'parent') {
            return $from->parent;
        }
        $level = $rule;
        for ($u = $from->parent; $u !== null; $u = $u->parent) {
            if ($u->level === $level) {
                return $u;
            }
        }

        return null;
    }

    /** What a place owes for a month by the church's rule: its share of the giving received there that month. */
    public function due(ChurchUnit $from, string $period): ?int
    {
        $pct = $this->settings($from->church_id)->remit_percent;
        if ($pct === null) {
            return null;
        }
        $start = CarbonImmutable::parse("{$period}-01");
        $giving = (int) Gift::query()->where('unit_id', $from->id)->whereBetween('given_on', [$start->toDateString(), $start->endOfMonth()->toDateString()])->sum('amount_minor');

        return (int) round($giving * $pct / 100);
    }

    /** @param array<string, mixed> $d to_unit_id, period, amount_minor, sent_on, method, reference, note */
    public function sendRemittance(User $by, MoneyAccount $from, array $d): Remittance
    {
        $from = $this->account($by, $from->id);
        $to = ChurchUnit::query()->where('church_id', $by->church_id)->find($d['to_unit_id'] ?? null);
        if (! $to || ! in_array($to->id, $this->authz->lineage($from->unit), true) || $to->id === $from->unit_id) {
            throw new GivingException('A remittance goes to a place above the one sending it.');
        }
        $period = (string) ($d['period'] ?? '');
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)) {
            throw new GivingException('Choose the month it is for.');
        }
        $amount = $this->amount($d['amount_minor'] ?? 0);
        $method = (string) ($d['method'] ?? 'bank');
        if (! isset(Gift::METHODS[$method])) {
            throw new GivingException('Choose how it was sent.');
        }
        $ref = trim((string) ($d['reference'] ?? '')) ?: null;
        if ($method !== 'cash' && $ref === null) {
            throw new GivingException('Give the payment reference.');
        }
        $on = $this->day((string) ($d['sent_on'] ?? today()->toDateString()));
        $this->mustHold($from, $amount);
        $currency = $this->currency($by->church_id);

        return $this->recorder->transaction(function () use ($by, $from, $to, $period, $amount, $method, $ref, $on, $d, $currency) {
            $r = $this->recorder->save($by->actor(), new Remittance(['church_id' => $by->church_id, 'from_unit_id' => $from->unit_id, 'to_unit_id' => $to->id,
                'period' => $period, 'amount_minor' => $amount, 'currency' => $currency, 'sent_on' => $on, 'method' => $method, 'reference' => $ref,
                'note' => trim((string) ($d['note'] ?? '')) ?: null, 'from_account_id' => $from->id, 'sent_by' => $by->id]), 'remittance.sent');
            $this->recorder->save($by->actor(), new FinanceEntry(['church_id' => $by->church_id, 'unit_id' => $from->unit_id, 'money_account_id' => $from->id,
                'kind' => 'remit_out', 'amount_minor' => -$amount, 'currency' => $currency, 'on' => $on, 'party' => $to->name, 'reference' => $ref,
                'note' => "Remittance for {$period}", 'remittance_id' => $r->id, 'entered_by' => $by->id]), 'finance_entry.posted');

            return $r;
        });
    }

    /** The receiving place confirms the money came into one of its accounts. */
    public function receiveRemittance(User $by, Remittance $r, string $accountId): Remittance
    {
        $account = $this->account($by, $accountId);
        if ($account->unit_id !== $r->to_unit_id) {
            throw new GivingException('Choose an account at '.$r->toUnit?->name.'.');
        }
        if ($r->status !== 'sent') {
            throw new GivingException('This remittance is '.strtolower(Remittance::STATUSES[$r->status]).'.');
        }

        return $this->recorder->transaction(function () use ($by, $r, $account) {
            $this->recorder->save($by->actor(), new FinanceEntry(['church_id' => $r->church_id, 'unit_id' => $account->unit_id, 'money_account_id' => $account->id,
                'kind' => 'remit_in', 'amount_minor' => $r->amount_minor, 'currency' => $r->currency, 'on' => today()->toDateString(), 'party' => $r->fromUnit?->name,
                'reference' => $r->reference, 'note' => "Remittance for {$r->period}", 'remittance_id' => $r->id, 'entered_by' => $by->id]), 'finance_entry.posted');
            $r->fill(['status' => 'received', 'to_account_id' => $account->id, 'received_by' => $by->id, 'received_at' => now()]);

            return $this->recorder->save($by->actor(), $r, 'remittance.received');
        });
    }

    /** The sender takes back a remittance not yet received (sent in error): the money goes back into its account. */
    public function withdrawRemittance(User $by, Remittance $r, string $reason): Remittance
    {
        $this->mustManage($by, $r->fromUnit);
        if ($r->status !== 'sent') {
            throw new GivingException('Only a remittance not yet received can be withdrawn.');
        }
        if (mb_strlen(trim($reason)) < 3) {
            throw new GivingException('Say why it is withdrawn.');
        }
        $out = FinanceEntry::query()->where('remittance_id', $r->id)->where('kind', 'remit_out')->whereNull('reverses_id')->firstOrFail();

        return $this->recorder->transaction(function () use ($by, $r, $out, $reason) {
            $this->recorder->save($by->actor(), new FinanceEntry(['church_id' => $out->church_id, 'unit_id' => $out->unit_id, 'money_account_id' => $out->money_account_id,
                'kind' => 'remit_out', 'amount_minor' => -$out->amount_minor, 'currency' => $out->currency, 'on' => today()->toDateString(), 'party' => $out->party,
                'reference' => $out->reference, 'note' => mb_substr(trim($reason), 0, 255), 'remittance_id' => $r->id, 'reverses_id' => $out->id, 'entered_by' => $by->id]),
                'finance_entry.reversed', trim($reason));
            $r->fill(['status' => 'withdrawn', 'withdraw_reason' => mb_substr(trim($reason), 0, 255)]);

            return $this->recorder->save($by->actor(), $r, 'remittance.withdrawn', trim($reason));
        });
    }

    // ---- Income and expenditure -------------------------------------------------------------------------------------

    /**
     * For a place and those under it, between two days: giving by fund (from the gifts), other income and expenses
     * by category, remittances received and sent. Giving banked and transfers move money, so they are not counted.
     */
    public function statement(User $me, ChurchUnit $at, string $from, string $to): array
    {
        $this->mustSee($me, $at);
        $places = array_values(array_intersect($this->below($at), $this->authz->reach($me, 'finance.view')));
        $giving = DB::table('gifts')->join('giving_funds', 'giving_funds.id', '=', 'gifts.fund_id')->whereIn('gifts.unit_id', $places)
            ->whereBetween('gifts.given_on', [$from, $to])->groupBy('giving_funds.name')->orderBy('giving_funds.name')
            ->get(['giving_funds.name as name', DB::raw('sum(gifts.amount_minor) as amount')])->map(fn ($r) => ['name' => $r->name, 'amount_minor' => (int) $r->amount])->all();
        $byCategory = fn (string $kind) => DB::table('finance_entries')->join('finance_categories', 'finance_categories.id', '=', 'finance_entries.category_id')
            ->whereIn('finance_entries.unit_id', $places)->where('finance_entries.status', 'posted')->where('finance_entries.kind', $kind)
            ->whereBetween('finance_entries.on', [$from, $to])->groupBy('finance_categories.name')->orderBy('finance_categories.name')
            ->get(['finance_categories.name as name', DB::raw('sum(finance_entries.amount_minor) as amount')])
            ->map(fn ($r) => ['name' => $r->name, 'amount_minor' => abs((int) $r->amount)])->all();
        // Remittances between two places both in the statement are money moving inside it, not income or spending.
        $remit = fn (string $kind) => abs((int) FinanceEntry::query()->whereIn('unit_id', $places)->where('status', 'posted')->where('kind', $kind)
            ->whereBetween('on', [$from, $to])->whereHas('remittance', fn ($r) => $r->whereNotIn($kind === 'remit_in' ? 'from_unit_id' : 'to_unit_id', $places))
            ->sum('amount_minor'));
        $income = $byCategory('income');
        $expense = $byCategory('expense');
        $in = $remit('remit_in');
        $out = $remit('remit_out');
        $totalIn = array_sum(array_column($giving, 'amount_minor')) + array_sum(array_column($income, 'amount_minor')) + $in;
        $totalOut = array_sum(array_column($expense, 'amount_minor')) + $out;

        return ['place' => $at->name, 'from' => $from, 'to' => $to, 'currency' => $this->currency($me->church_id), 'giving' => $giving, 'income' => $income,
            'remittances_in_minor' => $in, 'expenses' => $expense, 'remittances_out_minor' => $out, 'total_in_minor' => $totalIn, 'total_out_minor' => $totalOut,
            'surplus_minor' => $totalIn - $totalOut];
    }

    // ---- Helpers ----------------------------------------------------------------------------------------------------

    public function maySee(User $me, ChurchUnit $unit): bool
    {
        return $this->authz->allows($me, 'finance.view', $unit);
    }

    /** An open account at a place where the person keeps the accounts. */
    private function account(User $by, string $id): MoneyAccount
    {
        $a = MoneyAccount::query()->where('church_id', $by->church_id)->with('unit')->find($id);
        if (! $a || ! $a->is_active) {
            throw new GivingException('Choose an open account.');
        }
        $this->mustManage($by, $a->unit);

        return $a;
    }

    /** @return list<string> the place and every place under it */
    private function below(ChurchUnit $at): array
    {
        $tree = ChurchUnit::query()->where('church_id', $at->church_id)->get(['id', 'parent_id'])->groupBy('parent_id');
        $out = [];
        for ($queue = [$at->id]; $queue !== [];) {
            $id = array_pop($queue);
            $out[] = $id;
            array_push($queue, ...($tree[$id] ?? collect())->pluck('id')->all());
        }

        return $out;
    }

    private function amount(mixed $v): int
    {
        $n = (int) $v;
        if ($n <= 0 || $n > 100_000_000_00) {
            throw new GivingException('Give the amount.');
        }

        return $n;
    }

    private function currency(string $churchId): string
    {
        return (string) (Church::query()->whereKey($churchId)->value('currency') ?: 'GHS');
    }

    /**
     * A date for something recorded with an inventory step (property bought years ago, say): it may go back further
     * than a year, but not before the account's own records begin. An account's balance is the sum of its entries,
     * so a payment from before then would wrongly lower today's balance.
     */
    private function dayWithinRecords(string $value, MoneyAccount $account): string
    {
        $d = CarbonImmutable::parse($value)->startOfDay();
        if ($d->gte(today()->subYear())) {
            return $this->day($value);
        }
        $first = FinanceEntry::query()->where('money_account_id', $account->id)->where('status', '!=', 'rejected')->min('on');
        if ($first === null || $d->lt(CarbonImmutable::parse($first))) {
            throw new GivingException("{$account->name}'s records ".($first ? 'begin on '.CarbonImmutable::parse($first)->format('j M Y') : 'have nothing yet')
                .', after '.$d->format('j M Y').'. The money left the account before its records begin, so recording it now would make the balance wrong.'
                .' Add it without recording it in the accounts.');
        }

        return $d->toDateString();
    }

    private function day(string $value): string
    {
        $d = CarbonImmutable::parse($value)->startOfDay();
        if ($d->gt(today()) || $d->lt(today()->subYear())) {
            throw new GivingException('The date is from a year ago up to today.');
        }

        return $d->toDateString();
    }

    /** A cash box cannot pay out more than it holds; a bank or wallet may (an overdraft is the bank's business). */
    private function mustHold(MoneyAccount $a, int $amount): void
    {
        if ($a->kind === 'cash' && ($this->balances([$a->id])[$a->id] ?? 0) < $amount) {
            throw new GivingException("{$a->name} holds less than that.");
        }
    }

    private function mustDecide(User $by, FinanceEntry $e): void
    {
        if ($e->status !== 'waiting') {
            throw new GivingException('This entry is not waiting for approval.');
        }
        if ($e->entered_by === $by->id) {
            throw new GivingException('Someone other than the person who entered it must decide.');
        }
        if (! $this->authz->allows($by, 'finance.approve', $e->unit)) {
            throw new GivingException('You may not approve payments there.');
        }
    }

    private function mustManage(User $by, ?ChurchUnit $at): void
    {
        if (! $at || $at->church_id !== $by->church_id || ! $at->is_active || ! $this->authz->allows($by, 'finance.manage', $at)) {
            throw new GivingException('You may not keep the accounts there.');
        }
    }

    private function mustSee(User $me, ChurchUnit $at): void
    {
        if ($at->church_id !== $me->church_id || ! $this->maySee($me, $at)) {
            throw new GivingException('You may not see the accounts there.');
        }
    }

    private function mustWide(User $by): void
    {
        if (! $this->authz->allows($by, 'finance.manage')) {
            throw new GivingException('Only those who keep the accounts church-wide may change this.');
        }
    }
}
