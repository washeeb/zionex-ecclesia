<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** What a gift is for: tithe, offering, a special seed, a building project. Kept by the church; closed, never deleted. */
class GivingFund extends Model
{
    use HasUuids;

    public const KINDS = ['tithe' => 'Tithe', 'offering' => 'Offering', 'thanksgiving' => 'Thanksgiving', 'seed' => 'Special seed',
        'project' => 'Project', 'welfare' => 'Welfare', 'other' => 'Other'];

    /** Offered on a church with no funds yet; the church chooses to add them. */
    public const USUAL = [['Tithe', 'tithe'], ['Offering', 'offering'], ['Thanksgiving', 'thanksgiving'], ['Special seed', 'seed'],
        ['Building fund', 'project'], ['Welfare', 'welfare']];

    protected $guarded = ['id', 'version'];

    protected $attributes = ['version' => 1, 'is_active' => true, 'sort' => 0];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'sort' => 'integer'];
    }
}
