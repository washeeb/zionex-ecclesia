<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A service's cash, counted by one person and confirmed by another; confirming posts a gift per fund. */
class OfferingCount extends Model
{
    use HasUuids;

    public const STATUSES = ['open' => 'Being counted', 'confirmed' => 'Confirmed', 'cancelled' => 'Cancelled'];

    protected $guarded = ['id', 'version'];

    protected $attributes = ['version' => 1, 'status' => 'open', 'total_minor' => 0];

    protected function casts(): array
    {
        return ['counted_on' => 'date:Y-m-d', 'notes_coins' => 'array', 'lines' => 'array', 'total_minor' => 'integer', 'confirmed_at' => 'datetime'];
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(ChurchUnit::class);
    }

    public function counter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'counted_by');
    }

    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }
}
