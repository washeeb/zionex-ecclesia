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
        'marital_status', 'invited_by', 'first_visit_on', 'allergies', 'care_notes'];

    protected $guarded = ['id', 'version', 'number', 'card_code', 'photo_path'];

    protected $attributes = ['version' => 1, 'status' => 'active'];

    protected function casts(): array
    {
        return ['date_of_birth' => 'date:Y-m-d', 'first_visit_on' => 'date:Y-m-d', 'status_on' => 'date:Y-m-d', 'erased_at' => 'datetime', 'number' => 'integer'];
    }

    /** Never written to the audit trail, only that they changed. */
    public function auditRedacted(): array
    {
        return [...self::PERSONAL, 'card_code', 'photo_path'];
    }

    /** Age in whole years today, or null without a date of birth. */
    /** The number in a search: COP-M00042, M00042, m42 or 42. */
    public static function numberFrom(string $q): ?int
    {
        return preg_match('/^(?:[A-Za-z0-9]{2,8}-)?m?0*(\d+)$/i', trim($q), $n) ? (int) $n[1] : null;
    }

    public function age(): ?int
    {
        return $this->date_of_birth?->age;
    }

    public function name(): string
    {
        return trim("{$this->first_name} {$this->last_name}");
    }

    /** The church's member number as shown: COP-M00042 (the church's code first). */
    public function reference(): string
    {
        return Church::codeOf($this->church_id).'-M'.str_pad((string) $this->number, 5, '0', STR_PAD_LEFT);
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

    public function attendances(): HasMany
    {
        return $this->hasMany(Attendance::class);
    }

    public function collectors(): HasMany
    {
        return $this->hasMany(ChildCollector::class, 'child_id');
    }

    public function groupMemberships(): HasMany
    {
        return $this->hasMany(GroupMember::class);
    }

    public function departmentMemberships(): HasMany
    {
        return $this->hasMany(DepartmentMember::class);
    }
}
