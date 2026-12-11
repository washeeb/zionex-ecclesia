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

    protected $hidden = ['stream_key'];

    protected $attributes = ['version' => 1, 'status' => 'scheduled', 'made_by_zoe' => false, 'live_cast' => false];

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'went_live_at' => 'datetime', 'ended_at' => 'datetime', 'made_by_zoe' => 'boolean', 'stream_key' => 'encrypted', 'live_cast' => 'boolean'];
    }

    public function auditRedacted(): array
    {
        return ['stream_key'];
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
