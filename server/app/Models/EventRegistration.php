<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Someone's place at an event: seats on one ticket type, confirmed or on the waiting list, paid or not, checked in. */
class EventRegistration extends Model
{
    use HasUuids;

    public const PAID_BY = ['cash' => 'Cash', 'momo' => 'Mobile money', 'other' => 'Other'];

    /** For showing how it was paid: the desk's ways, and paid online (part 7c). */
    public const PAID_LABELS = [...self::PAID_BY, 'online' => 'Paid online'];

    protected $guarded = ['id', 'version', 'number', 'code', 'receipt_no'];

    /** Kept out of outbox snapshots too: the code is a door key, the rest is personal. */
    protected $hidden = ['name', 'phone', 'email', 'code'];

    protected $attributes = ['version' => 1, 'seats' => 1, 'amount_minor' => 0];

    protected function casts(): array
    {
        return ['seats' => 'integer', 'amount_minor' => 'integer', 'number' => 'integer', 'paid_at' => 'datetime', 'refunded_at' => 'datetime',
            'checked_in_at' => 'datetime', 'cancelled_at' => 'datetime'];
    }

    /** Names, phones and e-mails of people who are not members stay out of the audit trail. */
    public function auditRedacted(): array
    {
        return ['name', 'phone', 'email', 'code'];
    }

    public function personName(): string
    {
        return $this->member?->name() ?? (string) $this->name;
    }

    public function reference(): string
    {
        return Church::codeOf($this->church_id).'-E'.str_pad((string) $this->number, 4, '0', STR_PAD_LEFT);
    }

    public function needsPayment(): bool
    {
        return $this->amount_minor > 0 && $this->paid_at === null;
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(EventTicket::class);
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }
}
