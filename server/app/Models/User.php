<?php

namespace App\Models;

use App\Domain\Licensing\Licence;
use App\Security\Authorizer;
use App\Security\Scope;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use SensitiveParameter;
use Spatie\LaravelPasskeys\Models\Concerns\HasPasskeys;
use Spatie\LaravelPasskeys\Models\Concerns\InteractsWithPasskeys;
use ZionEX\Platform\Audit\Actor;
use ZionEX\Platform\Audit\Recorder;
use ZionEX\Platform\Identity\TwoStepUser;

/** A member of staff: someone who signs in to the back office. */
class User extends Authenticatable implements HasPasskeys, TwoStepUser
{
    use HasUuids, InteractsWithPasskeys, Notifiable;

    protected $fillable = ['church_id', 'name', 'email', 'phone', 'password', 'is_active', 'signin_method', 'must_change_password'];

    protected $hidden = ['password', 'remember_token', 'app_authentication_secret', 'app_authentication_recovery_codes'];

    protected $attributes = ['version' => 1, 'is_active' => true, 'signin_method' => 'password'];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'is_active' => 'boolean',
            'must_change_password' => 'boolean',
            'last_signed_in_at' => 'datetime',
            'app_authentication_secret' => 'encrypted',
            'app_authentication_recovery_codes' => 'encrypted:array',
            'office_prefs' => 'array',
        ];
    }

    /** Never written to the audit trail, only that they changed. */
    public function auditRedacted(): array
    {
        return ['app_authentication_secret', 'app_authentication_recovery_codes', 'password'];
    }

    public function church(): BelongsTo
    {
        return $this->belongsTo(Church::class);
    }

    public function roleAssignments(): HasMany
    {
        return $this->hasMany(RoleAssignment::class);
    }

    public function actor(string $source = 'web'): Actor
    {
        $request = app()->runningInConsole() && ! app()->runningUnitTests() ? null : request();

        return new Actor(id: $this->id, name: $this->name, source: $source, tenantId: $this->church_id, ip: $request?->ip(), user: $this);
    }

    public function hasPermission(string $permission, ChurchUnit|Scope|null $at = null): bool
    {
        return app(Authorizer::class)->allows($this, $permission, $at);
    }

    /** Whether any of this person's roles asks for a second step at sign-in. */
    public function mustUseTwoStep(): bool
    {
        return $this->roleAssignments()->whereHas('role', fn ($q) => $q->where('two_step_required', true)->where('is_active', true))->exists();
    }

    public function getAppAuthenticationSecret(): ?string
    {
        return $this->app_authentication_secret;
    }

    /** Securing one's own sign-in is allowed even while the licence is read-only; it is still audited. */
    public function saveAppAuthenticationSecret(#[SensitiveParameter] ?string $secret): void
    {
        $this->app_authentication_secret = $secret;
        Licence::bypass(fn () => app(Recorder::class)->save($this->actor(), $this, $secret ? 'auth.two_step_on' : 'auth.two_step_off'));
    }

    public function getAppAuthenticationHolderName(): string
    {
        return $this->email;
    }

    public function getAppAuthenticationRecoveryCodes(): ?array
    {
        return $this->app_authentication_recovery_codes;
    }

    public function saveAppAuthenticationRecoveryCodes(#[SensitiveParameter] ?array $codes): void
    {
        $this->app_authentication_recovery_codes = $codes;
        Licence::bypass(fn () => app(Recorder::class)->save($this->actor(), $this, 'auth.recovery_codes_changed'));
    }

    public function usesSignInCode(): bool
    {
        return $this->signin_method === 'code';
    }
}
