<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A live service (part 10a): scheduled, live, then ended (or called off). Its recording can become a sermon. */
class LiveStream extends Model
{
    use HasUuids;

    public const STATUSES = ['scheduled' => 'Coming up', 'live' => 'Live now', 'ended' => 'Ended', 'cancelled' => 'Called off'];

    protected $guarded = ['id', 'version'];

    protected $attributes = ['version' => 1, 'status' => 'scheduled'];

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'went_live_at' => 'datetime', 'ended_at' => 'datetime'];
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(ChurchUnit::class);
    }

    public function sermon(): BelongsTo
    {
        return $this->belongsTo(Sermon::class);
    }
}
