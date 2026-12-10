<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/** A team that prays for the requests sent to it (intercessors), at a place. Its members are staff for now. */
class PrayerChain extends Model
{
    use HasUuids;

    protected $guarded = ['id', 'version'];

    protected $attributes = ['version' => 1, 'is_active' => true];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(ChurchUnit::class);
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'prayer_chain_members')->withPivot('id');
    }
}
