<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** One move of a supply into or out of stock. Never changed: a mistake is undone by a reversal. */
class SupplyMove extends Model
{
    use HasUuids;

    public const KINDS = ['received' => 'Received', 'used' => 'Used', 'counted' => 'Count difference', 'sent' => 'Sent to another place',
        'arrived' => 'Arrived from another place', 'reversal' => 'Reversal'];

    protected $guarded = ['id', 'version'];

    protected $attributes = ['version' => 1];

    protected function casts(): array
    {
        return ['on' => 'date:Y-m-d', 'quantity' => 'integer', 'cost_minor' => 'integer', 'value_minor' => 'integer'];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(SupplyItem::class, 'item_id');
    }

    public function doer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'by');
    }

    public function reversal(): HasOne
    {
        return $this->hasOne(self::class, 'reverses_id');
    }
}
