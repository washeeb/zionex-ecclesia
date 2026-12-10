<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Someone to call, visit or message (a first-timer most often), given to a member of staff, due on a day. */
class FollowUp extends Model
{
    use HasUuids;

    public const KINDS = ['call' => 'Call', 'visit' => 'Visit', 'message' => 'Message'];

    protected $guarded = ['id', 'version'];

    protected $attributes = ['version' => 1, 'status' => 'open'];

    protected function casts(): array
    {
        return ['due_on' => 'date:Y-m-d', 'done_at' => 'datetime'];
    }

    /** What was said on the call or visit can be personal: only that it changed reaches the audit trail. */
    public function auditRedacted(): array
    {
        return ['outcome'];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }
}
