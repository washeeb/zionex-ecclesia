<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A member or visitor of the church (the journey stage says which), at one assembly. Church records show religious
 * belief, special-category data under Act 843: personal fields never reach the audit trail, and are erased on request.
 */
class Member extends Model
{
    use HasUuids;

    public const STATUSES = ['active' => 'Active', 'moved_away' => 'Moved away', 'died' => 'Died', 'left' => 'Left the church', 'erased' => 'Erased on request'];

    public const HOUSEHOLD_ROLES = ['head' => 'Head', 'spouse' => 'Spouse', 'child' => 'Child', 'relative' => 'Relative', 'other' => 'Other'];

    public const PERSONAL = ['first_name', 'last_name', 'other_names', 'gender', 'date_of_birth', 'phone', 'email', 'address', 'occupation',
        'marital_status', 'invited_by', 'first_visit_on'];

    protected $guarded = ['id', 'version', 'number'];

    protected $attributes = ['version' => 1, 'status' => 'active'];

    protected function casts(): array
    {
        return ['date_of_birth' => 'date:Y-m-d', 'first_visit_on' => 'date:Y-m-d', 'status_on' => 'date:Y-m-d', 'erased_at' => 'datetime', 'number' => 'integer'];
    }

    /** Never written to the audit trail, only that they changed. */
    public function auditRedacted(): array
    {
        return self::PERSONAL;
    }

    public function name(): string
    {
        return trim("{$this->first_name} {$this->last_name}");
    }

    /** The church's member number as shown: M00042. */
    public function reference(): string
    {
        return 'M'.str_pad((string) $this->number, 5, '0', STR_PAD_LEFT);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(ChurchUnit::class);
    }

    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }

    public function stage(): BelongsTo
    {
        return $this->belongsTo(JourneyStage::class, 'journey_stage_id');
    }

    public function milestones(): HasMany
    {
        return $this->hasMany(MemberMilestone::class);
    }

    public function consents(): HasMany
    {
        return $this->hasMany(MemberConsent::class);
    }

    public function followUps(): HasMany
    {
        return $this->hasMany(FollowUp::class);
    }
}
