<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One attempt to pay online: a gift, or an event ticket. Recorded only once the provider confirms it. */
class OnlinePayment extends Model
{
    use HasUuids;

    public const STATUSES = ['pending' => 'Waiting for the provider', 'paid' => 'Paid', 'failed' => 'Not paid', 'mismatch' => 'Paid, but the amount differs',
        'expired' => 'Given up'];

    protected $guarded = ['id', 'version'];

    protected $hidden = ['name', 'phone', 'email'];

    protected $attributes = ['version' => 1, 'status' => 'pending'];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'paid_at' => 'datetime', 'checked_at' => 'datetime'];
    }

    /** The payer's details stay out of the audit trail and the outbox. */
    public function auditRedacted(): array
    {
        return ['name', 'phone', 'email', 'checkout_url'];
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(ChurchUnit::class);
    }

    public function fund(): BelongsTo
    {
        return $this->belongsTo(GivingFund::class);
    }

    public function registration(): BelongsTo
    {
        return $this->belongsTo(EventRegistration::class);
    }

    public function gift(): BelongsTo
    {
        return $this->belongsTo(Gift::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
