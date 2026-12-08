<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** A department or ministry (Youth, Women, Music…), set once for the church and run at any place. */
class Department extends Model
{
    use HasUuids;

    protected $guarded = ['id', 'version'];

    protected $attributes = ['version' => 1, 'is_active' => true];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
