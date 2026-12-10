<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** A step on the member journey (first-timer, visitor … worker, and the church's own). Closes, never deletes. */
class JourneyStage extends Model
{
    use HasUuids;

    protected $guarded = ['id', 'version'];

    protected $attributes = ['version' => 1, 'is_active' => true];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'position' => 'integer'];
    }
}
