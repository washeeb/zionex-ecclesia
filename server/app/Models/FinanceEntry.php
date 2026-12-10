<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A line in a place's cash book, posted and never changed: money in (above zero) or out (below zero) of one money
 * account. A mistake is reversed by an entry of the opposite amount. An expense over the church's limit waits for
 * a second person; only posted entries count.
 */
class FinanceEntry extends Model
{
    use HasUuids;

    public const KINDS = ['income' => 'Income', 'expense' => 'Expense', 'giving' => 'Giving banked', 'transfer' => 'Transfer',
        'remit_out' => 'Remittance sent', 'remit_in' => 'Remittance received'];

    protected $guarded = ['id', 'version'];

    protected $attributes = ['version' => 1, 'status' => 'posted'];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'on' => 'date:Y-m-d', 'decided_at' => 'datetime'];
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(ChurchUnit::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(MoneyAccount::class, 'money_account_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(FinanceCategory::class);
    }

    public function enterer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'entered_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function remittance(): BelongsTo
    {
        return $this->belongsTo(Remittance::class);
    }
}
