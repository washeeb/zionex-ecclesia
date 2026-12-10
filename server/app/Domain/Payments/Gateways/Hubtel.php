<?php

namespace App\Domain\Payments\Gateways;

use Illuminate\Http\Request;

/**
 * Hubtel Online Checkout (developers.hubtel.com): start with items/initiate (amount in cedis, our clientReference,
 * up to 32 characters), the payer pays on Hubtel's page (mobile money or card), check with the transaction status
 * service. Hubtel's notices are not signed, so a notice only names the payment to check; the status service, which
 * answers only servers on the account's IP allow-list, is what counts.
 */
final class Hubtel extends HttpPaymentGateway
{
    private const START = 'https://payproxyapi.hubtel.com/items/initiate';

    private const STATUS = 'https://api-txnstatus.hubtel.com/transactions';

    public function __construct(private readonly string $apiId, #[\SensitiveParameter] private readonly string $apiKey, private readonly string $merchant) {}

    protected function name(): string
    {
        return 'Hubtel';
    }

    public function start(array $p): array
    {
        $r = $this->call(fn ($http) => $http->withBasicAuth($this->apiId, $this->apiKey)->post(self::START, [
            'totalAmount' => (float) self::major($p['amount_minor']), 'description' => $p['description'], 'callbackUrl' => $p['notify_url'],
            'returnUrl' => $p['return_url'], 'cancellationUrl' => $p['return_url'], 'merchantAccountNumber' => $this->merchant,
            'clientReference' => $p['reference'],
        ]));

        return ['checkout_url' => (string) $r->json('data.checkoutUrl'), 'provider_ref' => $r->json('data.checkoutId')];
    }

    public function check(string $reference): array
    {
        $r = $this->call(fn ($http) => $http->withBasicAuth($this->apiId, $this->apiKey)
            ->get(self::STATUS.'/'.rawurlencode($this->merchant).'/status', ['clientReference' => $reference]));
        $status = strtolower((string) $r->json('data.status'));

        return ['state' => match ($status) {
            'paid', 'success', 'successful' => 'paid',
            'unpaid', 'failed', 'refunded', 'cancelled' => $status === 'unpaid' ? 'pending' : 'failed',
            default => 'pending',
        }, 'amount_minor' => self::minor($r->json('data.amount')), 'currency' => $r->json('data.currencyCode') ?? 'GHS',
            'provider_ref' => $r->json('data.transactionId') !== null ? (string) $r->json('data.transactionId') : null,
            'channel' => self::channel($r->json('data.paymentMethod')), 'said' => $r->json('message')];
    }

    public function noticeReference(Request $request): ?string
    {
        $ref = $request->json('Data.ClientReference') ?? $request->json('data.clientReference');

        return is_string($ref) ? $ref : null;
    }
}
