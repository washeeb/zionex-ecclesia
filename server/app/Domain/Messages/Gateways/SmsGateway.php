<?php

namespace App\Domain\Messages\Gateways;

/**
 * One SMS provider. Numbers are international digits without "+" (233241234567). A whole request that fails (wrong
 * keys, no credit, provider down) throws MessagingException with what the provider said; a number the provider
 * refuses comes back as not ok.
 */
interface SmsGateway
{
    /**
     * @param  list<array{to: string, text: string}>  $batch
     * @return list<array{ok: bool, ref: ?string, error: ?string}> in the same order
     */
    public function send(string $sender, array $batch): array;

    /**
     * What became of messages sent earlier.
     *
     * @param  list<array{ref: string, to: string}>  $items
     * @return array<int, array{state: ?string, error: ?string}> by the items' keys; state delivered, failed or null (not known yet)
     */
    public function status(array $items): array;

    /** The credit left, in the provider's words, or null when the provider has no balance check. */
    public function balance(): ?string;
}
