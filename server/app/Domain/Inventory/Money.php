<?php

namespace App\Domain\Inventory;

use App\Domain\Giving\Finance;
use App\Models\FinanceCategory;
use App\Models\FinanceEntry;
use App\Models\MoneyAccount;
use App\Models\User;
use App\Security\Authorizer;

/**
 * Inventory and the church accounts (part 7b). Supplies bought and property bought can be recorded as an expense,
 * and property sold as income, in the same step. The cash book's own rules still apply: finance.manage at the
 * account's place, approval of large expenses, a cash box cannot go below nothing. Undoing the inventory step undoes
 * its entry too. Only when the licence names giving (the church accounts) as well.
 */
final class Money
{
    public function __construct(private readonly Finance $finance, private readonly Authorizer $authz) {}

    /** Accounts and categories the person may record to, or null when they keep no accounts. */
    public function options(User $me): ?array
    {
        if (! Authorizer::licensed('finance.manage')) {
            return null;
        }
        $places = $this->authz->reach($me, 'finance.manage');
        if ($places === []) {
            return null;
        }
        $accounts = MoneyAccount::query()->where('church_id', $me->church_id)->where('is_active', true)->whereIn('unit_id', $places)->with('unit:id,name')
            ->orderBy('name')->get();
        $categories = FinanceCategory::query()->where('church_id', $me->church_id)->where('is_active', true)->orderBy('sort')->orderBy('name')->get(['id', 'name', 'kind']);

        return ['accounts' => $accounts->map(fn (MoneyAccount $a) => ['id' => $a->id, 'name' => $a->name, 'unit' => $a->unit?->name])->values(),
            'expense' => $categories->where('kind', 'expense')->map(fn ($c) => ['id' => $c->id, 'name' => $c->name])->values(),
            'income' => $categories->where('kind', 'income')->map(fn ($c) => ['id' => $c->id, 'name' => $c->name])->values()];
    }

    /** Wanted when an account is chosen. @param array<string, mixed> $d money_account_id, category_id */
    public static function wanted(array $d): bool
    {
        return filled($d['money_account_id'] ?? null);
    }

    /** Record it in the cash book; runs inside the caller's transaction, so a refusal there undoes both. */
    public function record(User $by, string $kind, array $d, int $amountMinor, string $on, ?string $party, ?string $reference, string $note): FinanceEntry
    {
        if (! Authorizer::licensed('finance.manage')) {
            throw new InventoryException('The church accounts are not part of this licence.');
        }
        if ($amountMinor <= 0) {
            throw new InventoryException('Give the amount to record it in the accounts.');
        }

        return $this->finance->record($by, ['money_account_id' => $d['money_account_id'], 'kind' => $kind, 'category_id' => $d['category_id'] ?? null,
            'amount_minor' => $amountMinor, 'on' => $on, 'party' => $party, 'reference' => $reference, 'note' => mb_substr($note, 0, 255),
            // Bought long ago: on its own day, if the account's records reach back that far.
            'records_reach' => true]);
    }

    /** Undo an entry made with an inventory step: reversed if posted; one still waiting for approval must be turned down first. */
    public function undo(User $by, ?string $entryId, string $reason): void
    {
        $e = $entryId ? FinanceEntry::query()->find($entryId) : null;
        if (! $e || $e->status === 'rejected' || FinanceEntry::query()->where('reverses_id', $e->id)->exists()) {
            return;
        }
        if ($e->status === 'waiting') {
            throw new InventoryException('Its entry in the accounts is waiting for approval: have it turned down there first.');
        }
        $this->finance->reverse($by, $e, $reason);
    }
}
