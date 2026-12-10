<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** What a place plans to receive or spend in a category in a year. */
class Budget extends Model
{
    use HasUuids;

    protected $guarded = ['id', 'version'];

    protected $attributes = ['version' => 1];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'year' => 'integer'];
    }
}
