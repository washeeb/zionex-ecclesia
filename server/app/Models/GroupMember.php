<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Someone in a group, with their role there. Leaving sets left_on; the row stays as history. */
class GroupMember extends Model
{
    use HasUuids;

    public const ROLES = ['leader' => 'Leader', 'assistant' => 'Assistant leader', 'secretary' => 'Secretary', 'member' => 'Member'];

    protected $guarded = ['id', 'version'];

    protected $attributes = ['version' => 1, 'role' => 'member'];

    protected function casts(): array
    {
        return ['joined_on' => 'date:Y-m-d', 'left_on' => 'date:Y-m-d'];
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(ChurchGroup::class, 'group_id');
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }
}
