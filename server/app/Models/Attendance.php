<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A person checked in at a service: by their card, by name, or as a child in a children's room. */
class Attendance extends Model
{
    use HasUuids;

    public const HOW = ['card' => 'Member card', 'name' => 'By name', 'children' => 'Children\'s check-in'];

    protected $guarded = ['id', 'version'];

    protected $attributes = ['version' => 1];

    protected function casts(): array
    {
        return ['checked_in_at' => 'datetime', 'removed_at' => 'datetime'];
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }
}
