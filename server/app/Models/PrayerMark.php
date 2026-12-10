<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Someone on the chain prayed for a request (once per person; the time is when they last did). */
class PrayerMark extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['prayed_at' => 'datetime'];
    }
}
