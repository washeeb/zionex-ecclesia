<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Details a member asked to change in the member app (part 11a), waiting for the office. The values are personal: encrypted, never audited. */
class MemberChange extends Model
{
    use HasUuids;

    public const STATUSES = ['pending' => 'Waiting', 'approved' => 'Approved', 'declined' => 'Not approved', 'withdrawn' => 'Withdrawn'];

    protected $guarded = ['id', 'version'];

    protected $attributes = ['version' => 1, 'status' => 'pending'];

    protected function casts(): array
    {
        return ['changes' => 'encrypted:array', 'decided_at' => 'datetime'];
    }

    public function auditRedacted(): array
    {
        return ['changes'];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(MemberAccount::class, 'member_account_id');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
