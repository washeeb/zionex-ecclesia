<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Someone allowed to collect a child: a member (their own photo) or a named person with a photo kept here. */
class ChildCollector extends Model
{
    use HasUuids;

    protected $guarded = ['id', 'version'];

    protected $attributes = ['version' => 1, 'is_active' => true];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'photo_agreed_at' => 'datetime'];
    }

    /** Names, phones and photos of people who are not members: only that they changed reaches the audit trail. */
    public function auditRedacted(): array
    {
        return ['name', 'phone', 'photo_path'];
    }

    public function child(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'child_id');
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'collector_member_id');
    }

    public function displayName(): string
    {
        return $this->member?->name() ?? (string) $this->name;
    }
}
