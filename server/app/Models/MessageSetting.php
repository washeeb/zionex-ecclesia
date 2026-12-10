<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * How the church sends messages: its SMS provider, sender name and the provider's keys (encrypted; never shown back,
 * never in the audit trail or the outbox), the country code for local numbers, and who gets messages.
 */
class MessageSetting extends Model
{
    use HasUuids;

    public const PROVIDERS = ['hubtel' => 'Hubtel', 'arkesel' => 'Arkesel', 'mnotify' => 'mNotify (BMS)', 'twilio' => 'Twilio'];

    /** The keys each provider needs, with their labels. */
    public const KEYS = [
        'hubtel' => ['client_id' => 'Client ID', 'client_secret' => 'Client secret'],
        'arkesel' => ['api_key' => 'API key'],
        'mnotify' => ['api_key' => 'API key'],
        'twilio' => ['account_sid' => 'Account SID', 'auth_token' => 'Auth token'],
    ];

    public const AUDIENCE_RULES = [
        'not_refused' => 'Everyone who has not said no',
        'agreed' => 'Only those who agreed to messages',
    ];

    protected $guarded = ['id', 'version'];

    protected $hidden = ['credentials'];

    protected $attributes = ['version' => 1, 'country_code' => '233', 'audience_rule' => 'not_refused'];

    protected function casts(): array
    {
        return ['credentials' => 'encrypted:array'];
    }

    public function auditRedacted(): array
    {
        return ['credentials'];
    }

    public function smsReady(): bool
    {
        $keys = self::KEYS[$this->sms_provider] ?? null;

        return $keys !== null && $this->sms_sender && collect($keys)->keys()->every(fn ($k) => filled($this->credentials[$k] ?? null));
    }
}
