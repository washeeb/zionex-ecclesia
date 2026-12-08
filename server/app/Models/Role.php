<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A set of permissions (see App\Security\RoleCatalog), held at a place, or for one department or one group there
 * (scope). Rank orders the top roles: SyncLytics support, super admin, owner.
 */
class Role extends Model
{
    use HasUuids;

    protected $guarded = ['id', 'version'];

    protected $attributes = ['version' => 1, 'scope' => 'place', 'rank' => 0, 'is_active' => true];

    protected function casts(): array
    {
        return ['permissions' => 'array', 'two_step_required' => 'boolean', 'is_system' => 'boolean', 'is_active' => 'boolean', 'rank' => 'integer'];
    }

    public function isTop(): bool
    {
        return $this->rank > 0;
    }
}
