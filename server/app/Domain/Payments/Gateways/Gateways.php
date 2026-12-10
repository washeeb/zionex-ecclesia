<?php

namespace App\Domain\Payments\Gateways;

use App\Domain\Payments\PaymentException;
use App\Models\PaymentSetting;

/** The church's payment provider, from its payment settings. Tests bind their own. */
class Gateways
{
    public function for(PaymentSetting $settings, ?string $provider = null): PaymentGateway
    {
        $provider ??= $settings->provider;
        if (! $settings->ready() || $provider !== $settings->provider) {
            throw new PaymentException('Online payments are not set up.');
        }
        $c = $settings->credentials;

        return match ($provider) {
            'hubtel' => new Hubtel($c['api_id'], $c['api_key'], $c['merchant_account']),
            'paystack' => new Paystack($c['secret_key']),
            'flutterwave' => new Flutterwave($c['secret_key'], $c['webhook_hash']),
            'custom' => new Custom($c['start_url'], $c['status_url'], $c['token'], $c['webhook_secret']),
        };
    }
}
