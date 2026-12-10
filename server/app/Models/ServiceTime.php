<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A regular service at an assembly (Sunday 08:00 first service): each week's service is started from it. */
class ServiceTime extends Model
{
    use HasUuids;

    public const WEEKDAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

    protected $guarded = ['id', 'version'];

    protected $attributes = ['version' => 1, 'is_active' => true, 'has_children' => false];

    protected function casts(): array
    {
        return ['weekday' => 'integer', 'has_children' => 'boolean', 'is_active' => 'boolean'];
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(ChurchUnit::class);
    }
}
