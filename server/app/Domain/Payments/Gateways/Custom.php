<?php

namespace App\Domain\Payments\Gateways;

use Illuminate\Http\Request;

/**
 * A church's own payment gateway, built to this contract (set out in docs/payment-gateway.md):
 *  - start: POST {start_url} with a bearer token and JSON {reference, amount_minor, currency, description, name, email,
 *    phone, return_url, notify_url}; answers {checkout_url, provider_ref?}.
 *  - state: GET {status_url}?reference=… with the token; answers {status: paid|failed|pending, amount_minor, currency,
 *    provider_ref?, channel?}.
 *  - notices: POST to notify_url with JSON {reference} and the header X-Zoe-Signature, the HMAC-SHA256 of the body
 *    with the notice signing secret.
 */
final class Custom extends HttpPaymentGateway
{
    public function __construct(private readonly string $startUrl, private readonly string $statusUrl, #[\SensitiveParameter] private readonly string $token,
        #[\SensitiveParameter] private readonly string $secret) {}

    protected function name(): string
    {
        return 'The payment gateway';
    }

    public function start(array $p): array
    {
        $r = $this->call(fn ($http) => $http->withToken($this->token)->post($this->startUrl, $p));

        return ['checkout_url' => (string) $r->json('checkout_url'), 'provider_ref' => $r->json('provider_ref')];
    }

    public function check(string $reference): array
    {
        $r = $this->call(fn ($http) => $http->withToken($this->token)->get($this->statusUrl, ['reference' => $reference]));
        $status = (string) $r->json('status');

        return ['state' => in_array($status, ['paid', 'failed'], true) ? $status : 'pending',
            'amount_minor' => is_numeric($r->json('amount_minor')) ? (int) $r->json('amount_minor') : null, 'currency' => $r->json('currency'),
            'provider_ref' => $r->json('provider_ref'), 'channel' => self::channel($r->json('channel')), 'said' => $r->json('message')];
    }

    public function noticeReference(Request $request): ?string
    {
        $signature = (string) $request->header('X-Zoe-Signature');
        if ($signature === '' || ! hash_equals(hash_hmac('sha256', $request->getContent(), $this->secret), $signature)) {
            return null;
        }

        return $request->json('reference');
    }
}
