<?php

namespace App\Domain\Payments\Gateways;

use Illuminate\Http\Request;

/**
 * Flutterwave (developer.flutterwave.com, v3): start with /payments (amount in cedis, our tx_ref), the payer pays on
 * Flutterwave's page, check with /transactions/verify_by_reference. Notices carry the verif-hash header, the secret
 * hash the church set on its Flutterwave dashboard.
 */
final class Flutterwave extends HttpPaymentGateway
{
    private const BASE = 'https://api.flutterwave.com/v3';

    public function __construct(#[\SensitiveParameter] private readonly string $secret, #[\SensitiveParameter] private readonly string $hash) {}

    protected function name(): string
    {
        return 'Flutterwave';
    }

    public function start(array $p): array
    {
        $r = $this->call(fn ($http) => $http->withToken($this->secret)->post(self::BASE.'/payments', [
            'tx_ref' => $p['reference'], 'amount' => self::major($p['amount_minor']), 'currency' => $p['currency'], 'redirect_url' => $p['return_url'],
            'customer' => array_filter(['email' => $p['email'], 'phonenumber' => $p['phone'], 'name' => $p['name']]),
            'customizations' => ['title' => $p['description']],
        ]));

        return ['checkout_url' => (string) $r->json('data.link'), 'provider_ref' => null];
    }

    public function check(string $reference): array
    {
        $r = $this->call(fn ($http) => $http->withToken($this->secret)->get(self::BASE.'/transactions/verify_by_reference', ['tx_ref' => $reference]));
        $status = (string) $r->json('data.status');

        return ['state' => match ($status) {
            'successful' => 'paid',
            'failed', 'cancelled' => 'failed',
            default => 'pending',
        }, 'amount_minor' => self::minor($r->json('data.amount')), 'currency' => $r->json('data.currency'),
            'provider_ref' => $r->json('data.id') !== null ? (string) $r->json('data.id') : null, 'channel' => self::channel($r->json('data.payment_type')),
            'said' => $r->json('data.processor_response')];
    }

    public function noticeReference(Request $request): ?string
    {
        $given = (string) $request->header('verif-hash');
        if ($given === '' || ! hash_equals($this->hash, $given)) {
            return null;
        }

        return $request->json('data.tx_ref') ?? $request->json('txRef');
    }
}
