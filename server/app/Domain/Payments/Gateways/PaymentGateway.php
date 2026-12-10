<?php

namespace App\Domain\Payments\Gateways;

use Illuminate\Http\Request;

/**
 * One payment provider, used the same way for all: start a payment and send the payer to the provider's page; later,
 * ask the provider what became of it. What the provider says when the payer comes back or in its notice is never
 * taken on trust: it only tells Zoe which payment to check.
 */
interface PaymentGateway
{
    /**
     * @param  array{reference: string, amount_minor: int, currency: string, description: string, name: ?string, email: ?string, phone: ?string,
     *     return_url: string, notify_url: string}  $p
     * @return array{checkout_url: string, provider_ref: ?string}
     */
    public function start(array $p): array;

    /**
     * What became of a payment, from the provider itself.
     *
     * @return array{state: 'paid'|'failed'|'pending', amount_minor: ?int, currency: ?string, provider_ref: ?string, channel: ?string, said: ?string}
     */
    public function check(string $reference): array;

    /** Our reference from the provider's notice, when the notice is genuine (signed, where the provider signs); otherwise null. */
    public function noticeReference(Request $request): ?string;
}
