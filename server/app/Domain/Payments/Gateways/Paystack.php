<?php

namespace App\Domain\Payments\Gateways;

use Illuminate\Http\Request;

/**
 * Paystack (paystack.com/docs): start with transaction/initialize (amount in pesewas, our reference), the payer pays on
 * Paystack's page (card or mobile money), check with transaction/verify. Notices are signed: x-paystack-signature is
 * the HMAC-SHA512 of the body with the secret key.
 */
final class Paystack extends HttpPaymentGateway
{
    private const BASE = 'https://api.paystack.co';

    public function __construct(#[\SensitiveParameter] private readonly string $secret) {}

    protected function name(): string
    {
        return 'Paystack';
    }

    public function start(array $p): array
    {
        $r = $this->call(fn ($http) => $http->withToken($this->secret)->post(self::BASE.'/transaction/initialize', [
            'email' => $p['email'], 'amount' => $p['amount_minor'], 'currency' => $p['currency'], 'reference' => $p['reference'],
            'callback_url' => $p['return_url'], 'metadata' => ['description' => $p['description'], 'name' => $p['name']],
        ]));

        return ['checkout_url' => (string) $r->json('data.authorization_url'), 'provider_ref' => $r->json('data.access_code')];
    }

    public function check(string $reference): array
    {
        $r = $this->call(fn ($http) => $http->withToken($this->secret)->get(self::BASE.'/transaction/verify/'.rawurlencode($reference)));
        $status = (string) $r->json('data.status');

        return ['state' => match ($status) {
            'success' => 'paid',
            'failed', 'abandoned', 'reversed' => 'failed',
            default => 'pending',
        }, 'amount_minor' => is_numeric($r->json('data.amount')) ? (int) $r->json('data.amount') : null, 'currency' => $r->json('data.currency'),
            'provider_ref' => $r->json('data.id') !== null ? (string) $r->json('data.id') : null, 'channel' => self::channel($r->json('data.channel')),
            'said' => $r->json('data.gateway_response')];
    }

    public function noticeReference(Request $request): ?string
    {
        $signature = (string) $request->header('x-paystack-signature');
        if ($signature === '' || ! hash_equals(hash_hmac('sha512', $request->getContent(), $this->secret), $signature)) {
            return null;
        }

        return $request->json('data.reference');
    }
}
