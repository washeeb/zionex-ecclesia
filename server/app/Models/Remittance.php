<?php

namespace App\Models;

use App\Domain\Numbers;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Money a place sends to a place above it for a month; the receiving place confirms it came in. */
class Remittance extends Model
{
    use HasUuids;

    public const STATUSES = ['sent' => 'Sent', 'received' => 'Received', 'withdrawn' => 'Withdrawn'];

    protected $guarded = ['id', 'version'];

    protected $attributes = ['version' => 1, 'status' => 'sent'];

    /** Its number from the church's counter, taken inside the save's transaction (COP-RM000001). */
    protected static function booted(): void
    {
        static::creating(function (self $m) {
            $m->number ??= Numbers::next($m->church_id, 'remittance', 'RM');
        });
    }

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'sent_on' => 'date:Y-m-d', 'received_at' => 'datetime'];
    }

    public function fromUnit(): BelongsTo
    {
        return $this->belongsTo(ChurchUnit::class, 'from_unit_id');
    }

    public function toUnit(): BelongsTo
    {
        return $this->belongsTo(ChurchUnit::class, 'to_unit_id');
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }
}
