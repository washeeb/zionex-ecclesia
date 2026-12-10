<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A gift, posted: never changed. A mistake is reversed by a second row of the opposite amount (reverses_id), so
 * every total is the plain sum.
 */
class Gift extends Model
{
    use HasUuids;

    public const METHODS = ['cash' => 'Cash', 'momo' => 'Mobile money', 'cheque' => 'Cheque', 'bank' => 'Bank transfer', 'card' => 'Card'];

    /** Every way a gift can have come in, for showing it: the hand-entry ways, and paid online (recorded by Zoe itself). */
    public const LABELS = [...self::METHODS, 'online' => 'Paid online'];

    protected $guarded = ['id', 'version', 'receipt_no'];

    protected $hidden = ['giver_name'];

    protected $attributes = ['version' => 1];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'given_on' => 'date:Y-m-d'];
    }

    /** The name of someone who is not a member stays out of the audit trail. */
    public function auditRedacted(): array
    {
        return ['giver_name'];
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(ChurchUnit::class);
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function fund(): BelongsTo
    {
        return $this->belongsTo(GivingFund::class);
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function reversal(): HasOne
    {
        return $this->hasOne(Gift::class, 'reverses_id');
    }

    public function giverName(): string
    {
        return $this->member?->name() ?? ($this->giver_name ?: 'Anonymous');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
