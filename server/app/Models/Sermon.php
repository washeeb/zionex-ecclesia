<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A sermon (part 10a): who preached it, where and when, the scripture, notes, and its recording. */
class Sermon extends Model
{
    use HasUuids;

    protected $guarded = ['id', 'version'];

    protected $attributes = ['version' => 1, 'is_published' => false, 'recording_in_cloud' => false];

    protected function casts(): array
    {
        return ['preached_on' => 'date:Y-m-d', 'is_published' => 'boolean', 'published_at' => 'datetime', 'recording_in_cloud' => 'boolean'];
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(ChurchUnit::class);
    }

    public function series(): BelongsTo
    {
        return $this->belongsTo(SermonSeries::class, 'series_id');
    }

    public function speakerMember(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'speaker_member_id');
    }
}
