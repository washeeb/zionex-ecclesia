<?php

namespace App\Domain\Messages\Gateways;

use App\Domain\Messages\MessagingException;
use Illuminate\Http\Client\Response;

/**
 * Twilio Programmable Messaging: basic sign-in with the Account SID and Auth token; one request per number (Twilio
 * queues them); the sender is a phone number, an approved sender name, or a Messaging Service (MG…); status per
 * message SID. Numbers are written with "+".
 */
final class Twilio extends HttpGateway
{
    public function __construct(private readonly string $accountSid, #[\SensitiveParameter] private readonly string $authToken) {}

    protected function name(): string
    {
        return 'Twilio';
    }

    private function base(): string
    {
        return 'https://api.twilio.com/2010-04-01/Accounts/'.rawurlencode($this->accountSid).'/Messages';
    }

    public function send(string $sender, array $batch): array
    {
        $from = preg_match('/^MG[0-9a-fA-F]{32}$/', $sender) ? ['MessagingServiceSid' => $sender] : ['From' => $sender];
        $out = [];
        foreach ($batch as $i => $one) {
            try {
                $r = $this->call(fn ($http) => $http->withBasicAuth($this->accountSid, $this->authToken)->asForm()
                    ->post($this->base().'.json', ['To' => '+'.$one['to'], 'Body' => $one['text']] + $from));
                $out[$i] = ['ok' => true, 'ref' => (string) $r->json('sid'), 'error' => null];
            } catch (BadNumber $e) {
                $out[$i] = ['ok' => false, 'ref' => null, 'error' => mb_substr($e->getMessage(), 0, 250)];
            }
        }

        return $out;
    }

    /** One bad number is refused with 400; that number fails and the others go on. */
    protected function call(callable $request): Response
    {
        try {
            return parent::call($request);
        } catch (MessagingException $e) {
            if (str_contains($e->getMessage(), 'refused the request')) {
                throw new BadNumber($e->getMessage());
            }
            throw $e;
        }
    }

    public function status(array $items): array
    {
        $out = [];
        foreach ($items as $k => $item) {
            try {
                $r = $this->call(fn ($http) => $http->withBasicAuth($this->accountSid, $this->authToken)->get($this->base().'/'.rawurlencode($item['ref']).'.json'));
            } catch (BadNumber) {
                $out[$k] = ['state' => null, 'error' => null];

                continue;
            }
            $state = self::state($r->json('status'));
            $out[$k] = ['state' => $state, 'error' => $state === 'failed' ? 'Twilio: '.($r->json('error_message') ?? $r->json('status')).($r->json('error_code') ? ' ('.$r->json('error_code').')' : '') : null];
        }

        return $out;
    }

    public function balance(): ?string
    {
        return null;
    }
}
