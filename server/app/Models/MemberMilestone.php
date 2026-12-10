<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A member reached a journey stage on a day. Only ever added to: a mistake is put right by a newer milestone. */
class MemberMilestone extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['reached_on' => 'date:Y-m-d'];
    }

    public function stage(): BelongsTo
    {
        return $this->belongsTo(JourneyStage::class, 'journey_stage_id');
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
