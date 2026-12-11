<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A supply kept at a place (part 9b). Its stock is the sum of its moves; there is no stored stock figure to drift. */
class SupplyItem extends Model
{
    use HasUuids;

    protected $guarded = ['id', 'version'];

    protected $attributes = ['version' => 1, 'is_active' => true];

    protected function casts(): array
    {
        return ['low_at' => 'integer', 'is_active' => 'boolean'];
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(ChurchUnit::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function moves(): HasMany
    {
        return $this->hasMany(SupplyMove::class, 'item_id');
    }

    public function onHand(): int
    {
        return (int) $this->moves()->sum('quantity');
    }
}
