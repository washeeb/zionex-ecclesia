<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A duty at an assembly (ushers, sound desk, worship team): its team, and who serves on which day. */
class Rota extends Model
{
    use HasUuids;

    protected $guarded = ['id', 'version'];

    protected $attributes = ['version' => 1, 'per_day' => 1, 'is_active' => true];

    protected function casts(): array
    {
        return ['weekday' => 'integer', 'per_day' => 'integer', 'is_active' => 'boolean'];
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(ChurchUnit::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function team(): BelongsToMany
    {
        return $this->belongsToMany(Member::class, 'rota_members')->withTimestamps();
    }

    public function slots(): HasMany
    {
        return $this->hasMany(RotaSlot::class);
    }
}
