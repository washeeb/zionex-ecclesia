<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A prayer request, shared as widely as the person allowed: the pastors, a prayer chain, or the church. */
class PrayerRequest extends Model
{
    use HasUuids;

    public const SHARING = ['pastors' => 'The pastors only', 'chain' => 'A prayer chain', 'church' => 'The church (may be read out)'];

    public const SECRET = ['person_name', 'request', 'testimony'];

    protected $guarded = ['id', 'version'];

    protected $hidden = self::SECRET;

    protected $attributes = ['version' => 1, 'status' => 'open', 'anonymous' => false];

    protected function casts(): array
    {
        return ['person_name' => 'encrypted', 'request' => 'encrypted', 'testimony' => 'encrypted', 'anonymous' => 'boolean', 'from_app' => 'boolean', 'answered_at' => 'datetime'];
    }

    public function auditRedacted(): array
    {
        return self::SECRET;
    }

    public function personName(): string
    {
        return $this->member?->name() ?? ($this->person_name ?: 'Someone');
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(ChurchUnit::class);
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function chain(): BelongsTo
    {
        return $this->belongsTo(PrayerChain::class, 'prayer_chain_id');
    }

    public function marks(): HasMany
    {
        return $this->hasMany(PrayerMark::class);
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }
}
