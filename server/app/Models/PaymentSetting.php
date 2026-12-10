<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * How the church takes payments online: its provider and the provider's keys (encrypted; never shown back, never in
 * the audit trail or the outbox), and whether the giving page and event pay links are open.
 */
class PaymentSetting extends Model
{
    public const PROVIDERS = ['hubtel' => 'Hubtel', 'paystack' => 'Paystack', 'flutterwave' => 'Flutterwave', 'custom' => 'Our own payment gateway'];

    /** The keys each provider needs, with their labels. */
    public const KEYS = [
        'hubtel' => ['api_id' => 'API ID', 'api_key' => 'API key', 'merchant_account' => 'Merchant account number (POS sales ID)'],
        'paystack' => ['secret_key' => 'Secret key'],
        'flutterwave' => ['secret_key' => 'Secret key', 'webhook_hash' => 'Webhook secret hash'],
        'custom' => ['start_url' => 'Address that starts a payment', 'status_url' => 'Address that tells a payment\'s state', 'token' => 'Access token',
            'webhook_secret' => 'Notice signing secret'],
    ];

    /** Keys that are addresses, not secrets: shown back so they can be checked. */
    public const PLAIN = ['start_url', 'status_url', 'merchant_account', 'api_id'];

    protected $primaryKey = 'church_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = ['version'];

    protected $hidden = ['credentials'];

    protected $attributes = ['version' => 1, 'giving_open' => false, 'events_open' => false];

    protected function casts(): array
    {
        return ['credentials' => 'encrypted:array', 'giving_open' => 'boolean', 'events_open' => 'boolean'];
    }

    public function auditRedacted(): array
    {
        return ['credentials'];
    }

    public function ready(): bool
    {
        $keys = self::KEYS[$this->provider] ?? null;

        return $keys !== null && collect($keys)->keys()->every(fn ($k) => filled($this->credentials[$k] ?? null));
    }
}
