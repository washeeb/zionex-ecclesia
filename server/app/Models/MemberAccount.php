<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Spatie\LaravelPasskeys\Models\Concerns\HasPasskeys;
use ZionEX\Platform\Audit\Actor;

/**
 * A member's own sign-in to the member app (part 11a), made at their first sign-in. It holds no personal details:
 * those stay on the member's record. Audit rows name the member by number, never by name (Act 843).
 */
class MemberAccount extends Authenticatable implements HasPasskeys
{
    use HasUuids;

    protected $guarded = ['id', 'version'];

    protected $hidden = ['password', 'remember_token'];

    protected $attributes = ['version' => 1];

    protected function casts(): array
    {
        return ['password' => 'hashed', 'last_signed_in_at' => 'datetime'];
    }

    public function auditRedacted(): array
    {
        return ['password', 'remember_token'];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function passkeys(): HasMany
    {
        return $this->hasMany(MemberPasskey::class);
    }

    /** Who made a change from the member app: the member's number, never their name. */
    public function actor(): Actor
    {
        $request = app()->runningInConsole() && ! app()->runningUnitTests() ? null : request();

        return new Actor(id: $this->id, name: 'Member '.$this->member->reference(), source: 'app', tenantId: $this->church_id, ip: $request?->ip());
    }

    public function getPassKeyName(): string
    {
        return $this->member->reference();
    }

    public function getPassKeyId(): string
    {
        return $this->id;
    }

    public function getPassKeyDisplayName(): string
    {
        return $this->member->first_name ?: $this->member->reference();
    }
}
