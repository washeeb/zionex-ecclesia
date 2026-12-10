<?php

namespace App\Domain\Messages\Gateways;

use App\Domain\Messages\MessagingException;
use App\Models\MessageSetting;

/** The church's SMS provider, from its message settings. */
class Gateways
{
    public function for(MessageSetting $settings): SmsGateway
    {
        if (! $settings->smsReady()) {
            throw new MessagingException('Set up an SMS provider first (Messages → Message settings).');
        }
        $c = $settings->credentials;

        return match ($settings->sms_provider) {
            'hubtel' => new Hubtel($c['client_id'], $c['client_secret']),
            'arkesel' => new Arkesel($c['api_key']),
            'mnotify' => new Mnotify($c['api_key']),
            'twilio' => new Twilio($c['account_sid'], $c['auth_token']),
        };
    }
}
