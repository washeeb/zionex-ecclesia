<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** A set of permissions (see App\Security\RoleCatalog). */
class Role extends Model
{
    use HasUuids;

    protected $guarded = ['id', 'version'];

    protected $attributes = ['version' => 1];

    protected function casts(): array
    {
        return ['permissions' => 'array', 'two_step_required' => 'boolean', 'is_system' => 'boolean'];
    }
}
