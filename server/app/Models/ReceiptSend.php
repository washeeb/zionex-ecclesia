<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A receipt, ticket receipt or yearly giving statement sent to someone by SMS or e-mail (part 7d). */
class ReceiptSend extends Model
{
    use HasUuids;

    public const KINDS = ['gift' => 'Gift receipt', 'ticket' => 'Ticket receipt', 'statement' => 'Giving statement'];

    public const STATUSES = ['queued' => 'Waiting to go', 'sending' => 'Going now', 'sent' => 'Sent', 'failed' => 'Not sent'];

    protected $guarded = ['id', 'version'];

    protected $hidden = ['address'];

    protected $attributes = ['version' => 1, 'status' => 'queued'];

    protected function casts(): array
    {
        return ['year' => 'integer', 'sent_at' => 'datetime'];
    }

    public function auditRedacted(): array
    {
        return ['address'];
    }

    public function gift(): BelongsTo
    {
        return $this->belongsTo(Gift::class);
    }

    public function registration(): BelongsTo
    {
        return $this->belongsTo(EventRegistration::class);
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function asker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'asked_by');
    }
}
