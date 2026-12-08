<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** The church or denomination this installation serves (the tenant). */
class Church extends Model
{
    use HasUuids;

    protected $guarded = ['id', 'version'];

    protected $attributes = ['version' => 1, 'uses_areas' => true, 'uses_districts' => true];

    protected function casts(): array
    {
        return ['uses_areas' => 'boolean', 'uses_districts' => 'boolean', 'setup_completed_at' => 'datetime'];
    }

    public function units(): HasMany
    {
        return $this->hasMany(ChurchUnit::class);
    }

    public function headOffice(): ?ChurchUnit
    {
        return $this->units()->where('level', 'head_office')->first();
    }
}
