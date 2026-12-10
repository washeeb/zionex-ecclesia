<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** An SMS or e-mail to a group of members, sent now or at a set time. Who it went to is in its recipients. */
class Message extends Model
{
    use HasUuids;

    public const CHANNELS = ['sms' => 'SMS', 'email' => 'E-mail'];

    public const STATUSES = ['scheduled' => 'Scheduled', 'sending' => 'Sending', 'sent' => 'Sent', 'failed' => 'Stopped', 'cancelled' => 'Cancelled'];

    protected $guarded = ['id', 'version'];

    protected $attributes = ['version' => 1, 'status' => 'scheduled', 'made_by' => 'person'];

    protected function casts(): array
    {
        return ['audience' => 'array', 'send_at' => 'datetime', 'claimed_at' => 'datetime', 'finished_at' => 'datetime'];
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(ChurchUnit::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(MessageRecipient::class);
    }
}
