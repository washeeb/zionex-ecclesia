<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One service on one day at an assembly: who was checked in, the ushers' headcount, and the children's rooms. */
class Service extends Model
{
    use HasUuids;

    protected $guarded = ['id', 'version'];

    protected $attributes = ['version' => 1, 'status' => 'open', 'has_children' => false];

    protected function casts(): array
    {
        return ['held_on' => 'date:Y-m-d', 'has_children' => 'boolean', 'closed_at' => 'datetime', 'headcount_adults' => 'integer', 'headcount_children' => 'integer'];
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(ChurchUnit::class);
    }

    public function attendances(): HasMany
    {
        return $this->hasMany(Attendance::class);
    }

    public function childCheckins(): HasMany
    {
        return $this->hasMany(ChildCheckin::class);
    }

    public function label(): string
    {
        return "{$this->name}, {$this->held_on->format('D j M Y')}";
    }
}
