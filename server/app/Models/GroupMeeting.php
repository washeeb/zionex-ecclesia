<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/** A group's meeting on a day: the topic, how many visitors came, and which of its people were present. */
class GroupMeeting extends Model
{
    use HasUuids;

    protected $guarded = ['id', 'version'];

    protected $attributes = ['version' => 1, 'visitors' => 0];

    protected function casts(): array
    {
        return ['held_on' => 'date:Y-m-d', 'visitors' => 'integer'];
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(ChurchGroup::class, 'group_id');
    }

    public function present(): BelongsToMany
    {
        return $this->belongsToMany(Member::class, 'group_meeting_attendances')->withPivot('id');
    }
}
