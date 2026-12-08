<?php

namespace App\Models;

use App\Security\Scope;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A person holds a role at a place (and so at every place under it), for one department there, or for one group. */
class RoleAssignment extends Model
{
    use HasUuids;

    protected $guarded = ['id', 'version'];

    protected $attributes = ['version' => 1];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(ChurchUnit::class, 'unit_id');
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(ChurchGroup::class, 'group_id');
    }

    public function scope(): Scope
    {
        return new Scope($this->unit, $this->department_id, $this->group_id);
    }
}
