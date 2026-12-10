<?php

namespace App\Domain\Messages\Gateways;

use Illuminate\Http\Client\PendingRequest;

/**
 * Arkesel SMS API v2 (developers.arkesel.com, spec 2.4.0): the key in the "api-key" header; one request per wording
 * for up to 100 numbers, each number gets its own id; delivery by "message-reports" for up to 100 ids; balance.
 */
final class Arkesel extends HttpGateway
{
    private const BASE = 'https://sms.arkesel.com/api/v2';

    public function __construct(#[\SensitiveParameter] private readonly string $apiKey) {}

    protected function name(): string
    {
        return 'Arkesel';
    }

    protected function http(): PendingRequest
    {
        return parent::http()->withHeaders(['api-key' => $this->apiKey]);
    }

    public function send(string $sender, array $batch): array
    {
        $out = [];
        foreach (self::byText($batch) as $text => $numbers) {
            foreach (array_chunk($numbers, 100, true) as $chunk) {
                $r = $this->call(fn ($http) => $http->post(self::BASE.'/sms/send', ['sender' => $sender, 'message' => (string) $text, 'recipients' => array_values($chunk)]));
                $ids = [];
                foreach ((array) $r->json('data', []) as $row) {
                    if (is_array($row) && isset($row['recipient'], $row['id'])) {
                        $ids[self::tail((string) $row['recipient'])] = (string) $row['id'];
                    }
                }
                foreach ($chunk as $i => $to) {
                    $ref = $ids[self::tail($to)] ?? null;
                    $out[$i] = ['ok' => $ref !== null, 'ref' => $ref, 'error' => $ref ? null : 'Arkesel did not take this number.'];
                }
            }
        }
        ksort($out);

        return array_values($out);
    }

    public function status(array $items): array
    {
        $out = [];
        foreach (array_chunk($items, 100, true) as $chunk) {
            $r = $this->call(fn ($http) => $http->post(self::BASE.'/sms/message-reports', ['msg_ids' => array_values(array_column($chunk, 'ref'))]));
            $data = (array) $r->json('data', []);
            foreach ($chunk as $k => $item) {
                $word = $data[$item['ref']]['status'] ?? null;
                $state = self::state(is_string($word) ? $word : null);
                $out[$k] = ['state' => $state, 'error' => $state === 'failed' ? "Arkesel: {$word}" : null];
            }
        }

        return $out;
    }

    public function balance(): ?string
    {
        $r = $this->call(fn ($http) => $http->get(self::BASE.'/clients/balance-details'));

        return trim(($r->json('data.sms_balance') ?? '?').' SMS credits; main balance '.($r->json('data.main_balance') ?? '?'));
    }
}
