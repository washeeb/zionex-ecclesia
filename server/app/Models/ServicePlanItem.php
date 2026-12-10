<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One part of an order of service: a song, a prayer, a reading, the sermon… and who leads it. */
class ServicePlanItem extends Model
{
    use HasUuids;

    public const KINDS = ['song' => 'Song', 'prayer' => 'Prayer', 'reading' => 'Reading', 'sermon' => 'Sermon', 'offering' => 'Offering',
        'announcements' => 'Announcements', 'testimony' => 'Testimony', 'special' => 'Special item', 'other' => 'Other'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['position' => 'integer', 'minutes' => 'integer'];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(ServicePlan::class, 'service_plan_id');
    }

    public function song(): BelongsTo
    {
        return $this->belongsTo(Song::class);
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }
}
