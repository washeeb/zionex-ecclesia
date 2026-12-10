<?php

namespace App\Domain\Messages\Gateways;

/**
 * mNotify, now BMS (developer.bms.africa, api.mnotify.com): the key as the "key" query value; "quick" bulk SMS for up
 * to 100 numbers per wording, which returns one campaign id; delivery per campaign, matched by number; balance.
 * Only numbers in Ghana, Senegal, Côte d'Ivoire and the account's own country go through this way.
 */
final class Mnotify extends HttpGateway
{
    private const BASE = 'https://api.mnotify.com/api';

    public function __construct(#[\SensitiveParameter] private readonly string $apiKey) {}

    protected function name(): string
    {
        return 'mNotify';
    }

    private function url(string $path): string
    {
        return self::BASE.$path.'?'.http_build_query(['key' => $this->apiKey]);
    }

    public function send(string $sender, array $batch): array
    {
        $out = [];
        foreach (self::byText($batch) as $text => $numbers) {
            foreach (array_chunk($numbers, 100, true) as $chunk) {
                $r = $this->call(fn ($http) => $http->post($this->url('/sms/quick'), ['recipient' => array_values($chunk), 'sender' => $sender,
                    'message' => (string) $text, 'is_schedule' => false, 'schedule_date' => '']));
                $ref = $r->json('summary._id');
                $ok = $r->json('status') === 'success' && is_string($ref) && $ref !== '';
                foreach ($chunk as $i => $to) {
                    $out[$i] = ['ok' => $ok, 'ref' => $ok ? $ref : null, 'error' => $ok ? null : 'mNotify did not take the message'.$this->said($r).'.'];
                }
            }
        }
        ksort($out);

        return array_values($out);
    }

    public function status(array $items): array
    {
        $out = [];
        $byCampaign = [];
        foreach ($items as $k => $item) {
            $byCampaign[$item['ref']][$k] = $item['to'];
        }
        foreach ($byCampaign as $campaign => $numbers) {
            $r = $this->call(fn ($http) => $http->get($this->url('/campaign/'.rawurlencode($campaign))));
            $words = [];
            foreach ((array) $r->json('report', []) as $row) {
                if (is_array($row) && isset($row['recipient'])) {
                    $words[self::tail((string) $row['recipient'])] = (string) ($row['status'] ?? '');
                }
            }
            foreach ($numbers as $k => $to) {
                $word = $words[self::tail($to)] ?? null;
                $state = self::state($word);
                $out[$k] = ['state' => $state, 'error' => $state === 'failed' ? "mNotify: {$word}" : null];
            }
        }

        return $out;
    }

    public function balance(): ?string
    {
        $r = $this->call(fn ($http) => $http->get($this->url('/balance/sms')));
        $bonus = $r->json('bonus');

        return ($r->json('balance') ?? '?').' SMS credits'.($bonus ? " ({$bonus} bonus)" : '');
    }
}
