<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Someone the church is caring for (bereaved, in hospital, in hardship…), at an assembly, with carers and a log of
 * visits and calls. What was said is encrypted, never in the audit trail or the outbox ($hidden keeps it out of every
 * snapshot), and read only by those who need to know.
 */
class CareCase extends Model
{
    use HasUuids;

    public const KINDS = ['bereavement' => 'Bereavement', 'sickness' => 'Sickness', 'hospital' => 'In hospital', 'counselling' => 'Counselling',
        'family' => 'Marriage and family', 'hardship' => 'Hardship', 'new_baby' => 'New baby', 'spiritual' => 'Spiritual help', 'other' => 'Other'];

    /** Encrypted, hidden from snapshots, redacted in the audit trail. */
    public const SECRET = ['person_name', 'person_phone', 'summary', 'outcome'];

    protected $guarded = ['id', 'version', 'number'];

    protected $hidden = self::SECRET;

    protected $attributes = ['version' => 1, 'status' => 'open', 'confidential' => false, 'urgent' => false];

    protected function casts(): array
    {
        return ['person_name' => 'encrypted', 'person_phone' => 'encrypted', 'summary' => 'encrypted', 'outcome' => 'encrypted',
            'confidential' => 'boolean', 'urgent' => 'boolean', 'next_contact_on' => 'date:Y-m-d', 'closed_at' => 'datetime', 'number' => 'integer'];
    }

    public function auditRedacted(): array
    {
        return self::SECRET;
    }

    public function reference(): string
    {
        return Church::codeOf($this->church_id).'-C'.str_pad((string) $this->number, 5, '0', STR_PAD_LEFT);
    }

    /** Who the case is for: the member's name, or the person named on it. */
    public function personName(): string
    {
        return $this->member?->name() ?? (string) $this->person_name;
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(ChurchUnit::class);
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function carers(): HasMany
    {
        return $this->hasMany(CareCarer::class);
    }

    public function notes(): HasMany
    {
        return $this->hasMany(CareNote::class);
    }

    public function raiser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'raised_by');
    }
}
