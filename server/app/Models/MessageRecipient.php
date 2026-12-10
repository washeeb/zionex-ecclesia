<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One person a message was for: the number or address it went to, and what became of it. */
class MessageRecipient extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    public const STATUSES = ['queued' => 'Waiting', 'sent' => 'Sent', 'delivered' => 'Delivered', 'failed' => 'Not delivered', 'skipped' => 'Not sent'];

    public const SKIPPED = [
        'no_address' => 'No number or e-mail',
        'refused' => 'Said no to messages',
        'not_agreed' => 'Not asked yet',
        'opted_out' => 'Asked for no more messages',
        'same_address' => 'Same number as someone else on the list',
    ];

    protected $guarded = ['id'];

    protected $hidden = ['address'];

    protected function casts(): array
    {
        return ['sent_at' => 'datetime', 'checked_at' => 'datetime', 'done_at' => 'datetime'];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }
}
