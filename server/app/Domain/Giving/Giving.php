<?php

namespace App\Domain\Giving;

use App\Domain\Numbers;
use App\Domain\Projects\Projects;
use App\Models\Church;
use App\Models\ChurchUnit;
use App\Models\Gift;
use App\Models\GivingFund;
use App\Models\Member;
use App\Models\OfferingCount;
use App\Models\OnlinePayment;
use App\Models\Pledge;
use App\Models\User;
use App\Security\Authorizer;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use ZionEX\Platform\Audit\Actor;
use ZionEX\Platform\Audit\Recorder;

/**
 * Giving (part 7a, a paid extra: nothing here works unless the licence names "giving").
 *  - giving.record at a place: record gifts there (cash, mobile money, cheque, bank, card), count a service's
 *    offering, take pledges, reverse a mistake with a reason. Church-wide: keep the funds.
 *  - giving.view at a place: see the gifts, counts and pledges there and below, statements and totals.
 * A gift is posted and never changed; a mistake is reversed by a gift of the opposite amount. An offering count is
 * confirmed by a second person, never the one who counted it; confirming posts one gift per fund.
 * Money is in minor units of the church's currency.
 */
final class Giving
{
    /** Notes and coins per currency, in minor units, largest first. Other currencies are counted as a total. */
    public const CASH = [
        'GHS' => [20000, 10000, 5000, 2000, 1000, 500, 200, 100, 50, 20, 10, 5, 1],
    ];

    public function __construct(private readonly Recorder $recorder, private readonly Authorizer $authz) {}

    // ---- Funds ------------------------------------------------------------------------------------------------------

    /** @return list<GivingFund> open ones first by order and name */
    public function funds(string $churchId, bool $withClosed = false): array
    {
        return GivingFund::query()->where('church_id', $churchId)->when(! $withClosed, fn ($q) => $q->where('is_active', true))
            ->orderByDesc('is_active')->orderBy('sort')->orderBy('name')->get()->all();
    }

    public function saveFund(User $by, ?GivingFund $fund, string $name, string $kind, bool $open = true): GivingFund
    {
        $this->mustKeepFunds($by);
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 80) {
            throw new GivingException('Give the fund a name (up to 80 characters).');
        }
        if (! isset(GivingFund::KINDS[$kind])) {
            throw new GivingException('Choose what kind of fund it is.');
        }
        $clash = GivingFund::query()->where('church_id', $by->church_id)->whereRaw('lower(name) = ?', [mb_strtolower($name)])
            ->when($fund, fn ($q) => $q->whereKeyNot($fund->id))->exists();
        if ($clash) {
            throw new GivingException("There is already a fund called {$name}.");
        }
        $fund ??= new GivingFund(['church_id' => $by->church_id, 'sort' => GivingFund::query()->where('church_id', $by->church_id)->count()]);
        $fund->fill(['name' => $name, 'kind' => $kind, 'is_active' => $open]);

        return $this->recorder->transaction(fn () => $this->recorder->save($by->actor(), $fund, $fund->exists ? 'giving_fund.changed' : 'giving_fund.added'));
    }

    /** Adds the usual funds the church does not have yet. @return int how many were added */
    public function addUsualFunds(User $by): int
    {
        $this->mustKeepFunds($by);
        $have = GivingFund::query()->where('church_id', $by->church_id)->pluck('name')->map(fn ($n) => mb_strtolower($n))->all();
        $added = 0;
        foreach (GivingFund::USUAL as [$name, $kind]) {
            if (! in_array(mb_strtolower($name), $have, true)) {
                $this->saveFund($by, null, $name, $kind);
                $added++;
            }
        }

        return $added;
    }

    // ---- Gifts ------------------------------------------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $d  member_id | giver_name (neither: anonymous), fund_id, amount_minor, method, reference, given_on, pledge_id, note
     */
    public function record(User $by, ChurchUnit $at, array $d): Gift
    {
        $this->mustRecordAt($by, $at);
        $fund = $this->fund($by->church_id, (string) ($d['fund_id'] ?? ''));
        $member = filled($d['member_id'] ?? null) ? Member::query()->where('church_id', $by->church_id)->find($d['member_id']) : null;
        if (filled($d['member_id'] ?? null) && ! $member) {
            throw new GivingException('There is no such member.');
        }
        $amount = (int) ($d['amount_minor'] ?? 0);
        if ($amount <= 0 || $amount > 100_000_000_00) {
            throw new GivingException('Give the amount.');
        }
        $method = (string) ($d['method'] ?? 'cash');
        if (! isset(Gift::METHODS[$method])) {
            throw new GivingException('Choose how it was given.');
        }
        $reference = trim((string) ($d['reference'] ?? '')) ?: null;
        if ($method !== 'cash' && $reference === null) {
            throw new GivingException('Give the '.match ($method) {
                'momo' => 'mobile-money transaction ID',
                'cheque' => 'cheque number',
                default => 'payment reference',
            }.'.');
        }
        $on = $this->day((string) ($d['given_on'] ?? today()->toDateString()));
        $pledge = null;
        if (filled($d['pledge_id'] ?? null)) {
            $pledge = Pledge::query()->where('church_id', $by->church_id)->find($d['pledge_id']);
            if (! $pledge || $pledge->status !== 'open' || $pledge->member_id !== $member?->id || $pledge->fund_id !== $fund->id) {
                throw new GivingException('That pledge is not this member\'s open pledge to this fund.');
            }
        }
        // Towards a project of this place or one above it (part 8b), when the licence has both giving and projects.
        $project = app(Projects::class)->forMoney($d['project_id'] ?? null, $at);
        $gift = new Gift(['church_id' => $by->church_id, 'unit_id' => $at->id, 'member_id' => $member?->id, 'project_id' => $project?->id,
            'giver_name' => $member ? null : (trim((string) ($d['giver_name'] ?? '')) ?: null), 'fund_id' => $fund->id, 'amount_minor' => $amount,
            'currency' => $this->currency($by->church_id), 'method' => $method, 'reference' => $reference, 'given_on' => $on,
            'pledge_id' => $pledge?->id, 'note' => trim((string) ($d['note'] ?? '')) ?: null, 'recorded_by' => $by->id]);

        return $this->recorder->transaction(function () use ($by, $gift) {
            // A receipt for anyone named; an anonymous gift has no one to give it to.
            if ($gift->member_id || $gift->giver_name) {
                $gift->forceFill(['receipt_no' => Numbers::next($gift->church_id, 'gift_receipt', 'GR')]);
            }

            $gift = $this->recorder->save($by->actor(), $gift, 'gift.recorded');
            app(Receipts::class)->afterGift($gift); // by SMS or e-mail, when the church sends receipts by itself (part 7d)

            return $gift;
        });
    }

    /**
     * A gift paid online and confirmed by the provider (part 7c): recorded by Zoe itself, inside the caller's
     * transaction, with a receipt number when the giver gave a name. Never called for a payment twice.
     */
    public function recordOnline(OnlinePayment $p): Gift
    {
        // From the member app (part 11b) the gift lands on the member's record.
        $gift = new Gift(['church_id' => $p->church_id, 'unit_id' => $p->unit_id, 'member_id' => $p->member_id, 'giver_name' => $p->name, 'fund_id' => $p->fund_id,
            'amount_minor' => $p->amount_minor, 'currency' => $p->currency, 'method' => 'online', 'reference' => mb_substr($p->provider_ref ?? $p->reference, 0, 60),
            'given_on' => today()->toDateString(), 'note' => 'Paid online ('.$p->reference.')', 'recorded_by' => null, 'project_id' => $p->project_id]);
        if ($gift->giver_name) {
            $gift->forceFill(['receipt_no' => Numbers::next($gift->church_id, 'gift_receipt', 'GR')]);
        }

        $gift = $this->recorder->save(Actor::system($p->church_id, 'Online payments', 'web'), $gift, 'gift.paid_online');
        app(Receipts::class)->afterGift($gift, $p);

        return $gift;
    }

    /** A mistake undone: a second gift of the opposite amount, with the reason. The first is never changed. */
    public function reverse(User $by, Gift $gift, string $reason): Gift
    {
        $this->mustRecordAt($by, $gift->unit);
        if ($gift->amount_minor <= 0 || $gift->reverses_id !== null) {
            throw new GivingException('A reversal cannot be reversed.');
        }
        if ($gift->count_id !== null) {
            throw new GivingException('This came from an offering count; reverse it by recording the correction on a new count.');
        }
        if (mb_strlen(trim($reason)) < 3) {
            throw new GivingException('Say why it is reversed.');
        }

        return $this->recorder->transaction(function () use ($by, $gift, $reason) {
            if (Gift::query()->where('reverses_id', $gift->id)->lockForUpdate()->exists()) {
                throw new GivingException('It is already reversed.');
            }
            $back = new Gift(['church_id' => $gift->church_id, 'unit_id' => $gift->unit_id, 'member_id' => $gift->member_id, 'giver_name' => $gift->giver_name,
                'fund_id' => $gift->fund_id, 'amount_minor' => -$gift->amount_minor, 'currency' => $gift->currency, 'method' => $gift->method,
                'reference' => $gift->reference, 'given_on' => today()->toDateString(), 'pledge_id' => $gift->pledge_id, 'reverses_id' => $gift->id, 'project_id' => $gift->project_id,
                'note' => mb_substr(trim($reason), 0, 255), 'recorded_by' => $by->id]);

            return $this->recorder->save($by->actor(), $back, 'gift.reversed', trim($reason));
        });
    }

    /** Gifts at the places where the person sees giving. */
    public function visible(User $me): Builder
    {
        return Gift::query()->where('church_id', $me->church_id)->whereIn('unit_id', $this->authz->reach($me, 'giving.view'));
    }

    public function maySee(User $me, ChurchUnit $unit): bool
    {
        return $this->authz->allows($me, 'giving.view', $unit);
    }

    // ---- Offering counts --------------------------------------------------------------------------------------------

    /** @param array<string, mixed> $d counted_on, service, notes_coins, lines [{fund_id, amount_minor}], note */
    public function saveCount(User $by, ?OfferingCount $count, ChurchUnit $at, array $d): OfferingCount
    {
        $this->mustRecordAt($by, $at);
        if ($count && $count->status !== 'open') {
            throw new GivingException('This count is '.strtolower(OfferingCount::STATUSES[$count->status]).'.');
        }
        $currency = $this->currency($by->church_id);
        $lines = [];
        foreach ((array) ($d['lines'] ?? []) as $l) {
            $amount = (int) ($l['amount_minor'] ?? 0);
            if ($amount < 0) {
                throw new GivingException('An amount cannot be below zero.');
            }
            if ($amount > 0) {
                $fund = $this->fund($by->church_id, (string) ($l['fund_id'] ?? ''));
                $lines[$fund->id] = ($lines[$fund->id] ?? 0) + $amount;
            }
        }
        $total = array_sum($lines);
        $cash = null;
        if (isset(self::CASH[$currency]) && ! empty($d['notes_coins'])) {
            $cash = [];
            foreach ((array) $d['notes_coins'] as $value => $n) {
                if (! in_array((int) $value, self::CASH[$currency], true) || (int) $n < 0) {
                    throw new GivingException('A note or coin was not recognised.');
                }
                if ((int) $n > 0) {
                    $cash[(string) (int) $value] = (int) $n;
                }
            }
        }
        $count ??= new OfferingCount(['church_id' => $by->church_id, 'counted_by' => $by->id, 'currency' => $currency]);
        // Whoever last changes the figures is the counter: the one who confirms must be someone else.
        $count->fill(['counted_by' => $by->id, 'unit_id' => $at->id, 'counted_on' => $this->day((string) ($d['counted_on'] ?? today()->toDateString())),
            'service' => trim((string) ($d['service'] ?? '')) ?: null, 'notes_coins' => $cash,
            'lines' => collect($lines)->map(fn ($a, $f) => ['fund_id' => $f, 'amount_minor' => $a])->values()->all(),
            'total_minor' => $total, 'note' => trim((string) ($d['note'] ?? '')) ?: null]);

        return $this->recorder->transaction(fn () => $this->recorder->save($by->actor(), $count, $count->exists ? 'offering_count.changed' : 'offering_count.started'));
    }

    /** The second person confirms: the notes and coins add up to the funds' total, and the gifts are posted. */
    public function confirmCount(User $by, OfferingCount $count): OfferingCount
    {
        $this->mustRecordAt($by, $count->unit);
        if ($count->status !== 'open') {
            throw new GivingException('Only a count being counted can be confirmed.');
        }
        if ($count->counted_by === $by->id) {
            throw new GivingException('Someone other than the person who last changed the count must confirm it.');
        }
        if ($count->total_minor <= 0) {
            throw new GivingException('Nothing has been counted.');
        }
        if ($count->notes_coins !== null) {
            $cash = collect($count->notes_coins)->sum(fn ($n, $v) => (int) $v * (int) $n);
            if ($cash !== $count->total_minor) {
                throw new GivingException('The notes and coins ('.self::money($cash, $count->currency).') do not add up to the funds ('
                    .self::money($count->total_minor, $count->currency).').');
            }
        }

        return $this->recorder->transaction(function () use ($by, $count) {
            foreach ($count->lines as $l) {
                $this->recorder->save($by->actor(), new Gift(['church_id' => $count->church_id, 'unit_id' => $count->unit_id, 'fund_id' => $l['fund_id'],
                    'amount_minor' => (int) $l['amount_minor'], 'currency' => $count->currency, 'method' => 'cash', 'given_on' => $count->counted_on->toDateString(),
                    'count_id' => $count->id, 'note' => $count->service, 'recorded_by' => $by->id]), 'gift.recorded');
            }
            $count->fill(['status' => 'confirmed', 'confirmed_by' => $by->id, 'confirmed_at' => now()]);

            return $this->recorder->save($by->actor(), $count, 'offering_count.confirmed');
        });
    }

    public function cancelCount(User $by, OfferingCount $count, string $reason): OfferingCount
    {
        $this->mustRecordAt($by, $count->unit);
        if ($count->status !== 'open') {
            throw new GivingException('Only a count being counted can be cancelled.');
        }
        if (mb_strlen(trim($reason)) < 3) {
            throw new GivingException('Say why it is cancelled.');
        }
        $count->fill(['status' => 'cancelled', 'cancel_reason' => mb_substr(trim($reason), 0, 255)]);

        return $this->recorder->transaction(fn () => $this->recorder->save($by->actor(), $count, 'offering_count.cancelled', trim($reason)));
    }

    // ---- Pledges ----------------------------------------------------------------------------------------------------

    /** @param array<string, mixed> $d member_id, fund_id, amount_minor, pledged_on, due_on, note */
    public function pledge(User $by, array $d): Pledge
    {
        $member = Member::query()->where('church_id', $by->church_id)->with('unit')->find($d['member_id'] ?? null);
        if (! $member) {
            throw new GivingException('Choose the member.');
        }
        $this->mustRecordAt($by, $member->unit);
        $fund = $this->fund($by->church_id, (string) ($d['fund_id'] ?? ''));
        $amount = (int) ($d['amount_minor'] ?? 0);
        if ($amount <= 0) {
            throw new GivingException('Give the amount pledged.');
        }
        $on = $this->day((string) ($d['pledged_on'] ?? today()->toDateString()));
        $due = filled($d['due_on'] ?? null) ? CarbonImmutable::parse($d['due_on'])->toDateString() : null;
        if ($due !== null && $due < $on) {
            throw new GivingException('The date it is due is on or after the day it was pledged.');
        }

        return $this->recorder->transaction(fn () => $this->recorder->save($by->actor(), new Pledge(['church_id' => $by->church_id, 'unit_id' => $member->unit_id,
            'member_id' => $member->id, 'fund_id' => $fund->id, 'amount_minor' => $amount, 'currency' => $this->currency($by->church_id), 'pledged_on' => $on,
            'due_on' => $due, 'note' => trim((string) ($d['note'] ?? '')) ?: null, 'created_by' => $by->id]), 'pledge.made'));
    }

    public function cancelPledge(User $by, Pledge $pledge, string $reason): Pledge
    {
        $this->mustRecordAt($by, $pledge->unit);
        if ($pledge->status !== 'open') {
            throw new GivingException('This pledge is already cancelled.');
        }
        if (mb_strlen(trim($reason)) < 3) {
            throw new GivingException('Say why it is cancelled.');
        }
        $pledge->fill(['status' => 'cancelled', 'cancel_reason' => mb_substr(trim($reason), 0, 255)]);

        return $this->recorder->transaction(fn () => $this->recorder->save($by->actor(), $pledge, 'pledge.cancelled', trim($reason)));
    }

    // ---- Statements and totals --------------------------------------------------------------------------------------

    /** A member's giving for a year: each gift (reversals included) and the total per fund. */
    public function statement(User $me, Member $member, int $year): array
    {
        if ($member->church_id !== $me->church_id || ! $this->maySee($me, $member->unit)) {
            throw new GivingException('You may not see this member\'s giving.');
        }
        $gifts = Gift::query()->where('member_id', $member->id)->whereYear('given_on', $year)->with('fund:id,name')->orderBy('given_on')->orderBy('created_at')->get();
        $funds = $gifts->groupBy('fund_id')->map(fn ($g) => ['fund' => $g->first()->fund->name, 'amount_minor' => (int) $g->sum('amount_minor')])
            ->sortBy('fund')->values()->all();

        return ['member' => $member->name(), 'number' => $member->reference(), 'year' => $year, 'currency' => $this->currency($me->church_id),
            'total_minor' => (int) $gifts->sum('amount_minor'), 'funds' => $funds, 'gifts' => $gifts];
    }

    /** Totals per fund and month at the places the person sees (or one place and those under it). @return list<array{fund: string, month: string, amount_minor: int}> */
    public function totals(User $me, string $from, string $to, ?ChurchUnit $under = null): array
    {
        $places = $this->authz->reach($me, 'giving.view');
        if ($under) {
            $tree = ChurchUnit::query()->where('church_id', $me->church_id)->get(['id', 'parent_id'])->groupBy('parent_id');
            $mine = [];
            for ($queue = [$under->id]; $queue !== [];) {
                $id = array_pop($queue);
                $mine[] = $id;
                array_push($queue, ...($tree[$id] ?? collect())->pluck('id')->all());
            }
            $places = array_values(array_intersect($places, $mine));
        }

        return DB::table('gifts')->join('giving_funds', 'giving_funds.id', '=', 'gifts.fund_id')->where('gifts.church_id', $me->church_id)
            ->whereIn('gifts.unit_id', $places)->whereBetween('gifts.given_on', [$from, $to])
            ->groupBy('giving_funds.name', DB::raw("to_char(gifts.given_on, 'YYYY-MM')"))
            ->orderBy(DB::raw("to_char(gifts.given_on, 'YYYY-MM')"))->orderBy('giving_funds.name')
            ->get(['giving_funds.name as fund', DB::raw("to_char(gifts.given_on, 'YYYY-MM') as month"), DB::raw('sum(gifts.amount_minor) as amount_minor')])
            ->map(fn ($r) => ['fund' => $r->fund, 'month' => $r->month, 'amount_minor' => (int) $r->amount_minor])->all();
    }

    public static function money(int $minor, string $currency): string
    {
        return $currency.' '.number_format($minor / 100, 2);
    }

    // ---- Helpers ----------------------------------------------------------------------------------------------------

    private function fund(string $churchId, string $id): GivingFund
    {
        $fund = GivingFund::query()->where('church_id', $churchId)->find($id);
        if (! $fund || ! $fund->is_active) {
            throw new GivingException('Choose an open fund.');
        }

        return $fund;
    }

    private function currency(string $churchId): string
    {
        return (string) (Church::query()->whereKey($churchId)->value('currency') ?: 'GHS');
    }

    /** A day no later than today and no more than a year back. */
    private function day(string $value): string
    {
        $d = CarbonImmutable::parse($value)->startOfDay();
        if ($d->gt(today()) || $d->lt(today()->subYear())) {
            throw new GivingException('The date is from a year ago up to today.');
        }

        return $d->toDateString();
    }

    private function mustRecordAt(User $by, ?ChurchUnit $at): void
    {
        if (! $at || $at->church_id !== $by->church_id || ! $at->is_active || ! $this->authz->allows($by, 'giving.record', $at)) {
            throw new GivingException('You may not record giving there.');
        }
    }

    private function mustKeepFunds(User $by): void
    {
        if (! $this->authz->allows($by, 'giving.record')) {
            throw new GivingException('Only those who record giving church-wide may change the funds.');
        }
    }
}
