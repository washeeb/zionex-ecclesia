<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One episode of the church's podcast (part 10c): its audio file and what the feed says about it. */
class PodcastEpisode extends Model
{
    use HasUuids;

    protected $guarded = ['id', 'version'];

    protected $attributes = ['version' => 1, 'is_published' => false, 'audio_in_cloud' => false];

    protected function casts(): array
    {
        return ['is_published' => 'boolean', 'published_at' => 'datetime', 'audio_bytes' => 'integer', 'duration_seconds' => 'integer', 'audio_in_cloud' => 'boolean'];
    }

    public function sermon(): BelongsTo
    {
        return $this->belongsTo(Sermon::class);
    }

    public function extension(): string
    {
        return $this->audio_mime === 'audio/mpeg' ? 'mp3' : 'm4a';
    }
}
