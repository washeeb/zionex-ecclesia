<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A group that meets at an assembly (home cell, fellowship, choir, team), under a department or on its own. */
class ChurchGroup extends Model
{
    use HasUuids;

    public const KINDS = ['cell' => 'Home cell', 'fellowship' => 'Fellowship', 'choir' => 'Choir', 'team' => 'Team', 'group' => 'Group'];

    protected $guarded = ['id', 'version'];

    protected $attributes = ['version' => 1, 'is_active' => true, 'kind' => 'group'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(ChurchUnit::class, 'unit_id');
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(GroupMember::class, 'group_id');
    }

    public function meetings(): HasMany
    {
        return $this->hasMany(GroupMeeting::class, 'group_id');
    }
}
