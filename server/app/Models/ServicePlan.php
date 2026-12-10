<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** The plan for one service: its theme, readings and order of service. */
class ServicePlan extends Model
{
    use HasUuids;

    protected $guarded = ['id', 'version'];

    protected $attributes = ['version' => 1, 'status' => 'draft'];

    protected function casts(): array
    {
        return ['held_on' => 'date'];
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(ChurchUnit::class);
    }

    public function serviceTime(): BelongsTo
    {
        return $this->belongsTo(ServiceTime::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(ServicePlanItem::class)->orderBy('position');
    }
}
