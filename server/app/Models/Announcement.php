<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A notice at a place, shown there and at the places under it from its first day to its last. */
class Announcement extends Model
{
    use HasUuids;

    public const STATUSES = ['draft' => 'Draft', 'published' => 'Published', 'withdrawn' => 'Withdrawn'];

    protected $guarded = ['id', 'version'];

    protected $attributes = ['version' => 1, 'status' => 'draft', 'pinned' => false];

    protected function casts(): array
    {
        return ['starts_on' => 'date:Y-m-d', 'ends_on' => 'date:Y-m-d', 'pinned' => 'boolean', 'published_at' => 'datetime'];
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(ChurchUnit::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
