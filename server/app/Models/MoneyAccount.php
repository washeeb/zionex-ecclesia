<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Where a place keeps money: a cash box, a bank account, a mobile-money wallet. */
class MoneyAccount extends Model
{
    use HasUuids;

    public const KINDS = ['cash' => 'Cash box', 'bank' => 'Bank account', 'momo' => 'Mobile-money wallet'];

    protected $guarded = ['id', 'version'];

    protected $attributes = ['version' => 1, 'is_active' => true];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(ChurchUnit::class);
    }
}
