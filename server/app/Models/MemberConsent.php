<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A member gave or withdrew consent for one purpose. Only ever added to; the newest per purpose is what holds. */
class MemberConsent extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['granted' => 'boolean', 'recorded_at' => 'datetime'];
    }

    /** A note can name people: only that it was written reaches the audit trail. */
    public function auditRedacted(): array
    {
        return ['note'];
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
