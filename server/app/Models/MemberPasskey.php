<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\LaravelPasskeys\Models\Passkey;

/** A member's passkey (part 11a): spatie's passkey, in its own table, belonging to a member account, never to staff. */
class MemberPasskey extends Passkey
{
    protected $table = 'member_passkeys';

    public function authenticatable(): BelongsTo
    {
        return $this->belongsTo(MemberAccount::class, 'member_account_id');
    }

    public function account(): BelongsTo
    {
        return $this->authenticatable();
    }
}
