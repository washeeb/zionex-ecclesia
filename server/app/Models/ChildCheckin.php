<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A child in a children's room at a service, until collected by someone with the pick-up code. */
class ChildCheckin extends Model
{
    use HasUuids;

    protected $guarded = ['id', 'version'];

    protected $attributes = ['version' => 1, 'status' => 'in', 'wrong_codes' => 0];

    protected function casts(): array
    {
        return ['checked_in_at' => 'datetime', 'collected_at' => 'datetime', 'code_matched' => 'boolean', 'wrong_codes' => 'integer'];
    }

    /** The pick-up code opens the door to a child: it never reaches the audit trail, nor do names of non-members. */
    public function auditRedacted(): array
    {
        return ['code', 'brought_by_name', 'collector_name'];
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    public function child(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'child_id');
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(ChildRoom::class);
    }

    public function broughtBy(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'brought_by_member_id');
    }

    public function collector(): BelongsTo
    {
        return $this->belongsTo(ChildCollector::class);
    }
}
