<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A kind of ticket for an event: free, or a price in minor units (pesewas) of the church's currency. */
class EventTicket extends Model
{
    use HasUuids;

    protected $guarded = ['id', 'version'];

    protected $attributes = ['version' => 1, 'price_minor' => 0, 'is_active' => true];

    protected function casts(): array
    {
        return ['price_minor' => 'integer', 'capacity' => 'integer', 'is_active' => 'boolean'];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }
}
