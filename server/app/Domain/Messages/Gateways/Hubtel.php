<?php

namespace App\Domain\Messages\Gateways;

use App\Domain\Messages\MessagingException;

/**
 * Hubtel SMS (developers.hubtel.com, sms.hubtel.com): basic sign-in with the Client ID and secret; one request per
 * wording for up to 100 numbers (batch simple send); each number gets its own messageId; status per messageId.
 * Hubtel only answers servers whose IP address is on the account's allow-list.
 */
final class Hubtel extends HttpGateway
{
    private const BASE = 'https://sms.hubtel.com/v1/messages';

    public function __construct(private readonly string $clientId, #[\SensitiveParameter] private readonly string $clientSecret) {}

    protected function name(): string
    {
        return 'Hubtel';
    }

    public function send(string $sender, array $batch): array
    {
        $out = [];
        foreach (self::byText($batch) as $text => $numbers) {
            foreach (array_chunk($numbers, 100, true) as $chunk) {
                $r = $this->call(fn ($http) => $http->withBasicAuth($this->clientId, $this->clientSecret)
                    ->post(self::BASE.'/batch/simple/send', ['From' => $sender, 'Recipients' => array_values($chunk), 'Content' => (string) $text]));
                $ids = [];
                foreach ((array) $r->json('data', []) as $row) {
                    if (is_array($row) && isset($row['recipient'], $row['messageId'])) {
                        $ids[self::tail((string) $row['recipient'])] = (string) $row['messageId'];
                    }
                }
                foreach ($chunk as $i => $to) {
                    $ref = $ids[self::tail($to)] ?? null;
                    $out[$i] = ['ok' => $ref !== null, 'ref' => $ref, 'error' => $ref ? null : 'Hubtel did not take this number.'];
                }
            }
        }
        ksort($out);

        return array_values($out);
    }

    public function status(array $items): array
    {
        $out = [];
        foreach ($items as $k => $item) {
            try {
                $r = $this->call(fn ($http) => $http->withBasicAuth($this->clientId, $this->clientSecret)->get(self::BASE.'/'.rawurlencode($item['ref'])));
            } catch (MessagingException) {
                $out[$k] = ['state' => null, 'error' => null];

                continue;
            }
            $word = $r->json('status') ?? $r->json('data.status');
            $out[$k] = ['state' => self::state(is_string($word) ? $word : null), 'error' => self::state(is_string($word) ? $word : null) === 'failed' ? "Hubtel: {$word}" : null];
        }

        return $out;
    }

    public function balance(): ?string
    {
        return null;
    }
}
