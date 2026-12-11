<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A run of sermons on one theme (part 10a). */
class SermonSeries extends Model
{
    use HasUuids;

    protected $table = 'sermon_series';

    protected $guarded = ['id', 'version'];

    protected $attributes = ['version' => 1, 'is_active' => true];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function sermons(): HasMany
    {
        return $this->hasMany(Sermon::class, 'series_id');
    }
}
