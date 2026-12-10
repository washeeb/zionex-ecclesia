<?php

namespace App\Domain\Messages\Gateways;

use App\Domain\Messages\MessagingException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/** What the four providers share: one way to call them, and plain words for what went wrong. */
abstract class HttpGateway implements SmsGateway
{
    abstract protected function name(): string;

    protected function http(): PendingRequest
    {
        return Http::timeout(30)->connectTimeout(10)->acceptJson();
    }

    /** Runs a request; throws with plain words when the provider cannot be reached or refuses the whole request. */
    protected function call(callable $request): Response
    {
        try {
            $response = $request($this->http());
        } catch (ConnectionException) {
            throw new MessagingException("{$this->name()} could not be reached. Check the server's internet connection and try again.");
        }
        if ($response->status() === 401 || $response->status() === 403) {
            throw new MessagingException("{$this->name()} did not accept the keys in Message settings{$this->said($response)}.");
        }
        if ($response->status() === 402) {
            throw new MessagingException("There is not enough SMS credit with {$this->name()}{$this->said($response)}. Top up, then send again.");
        }
        if ($response->failed()) {
            throw new MessagingException("{$this->name()} refused the request{$this->said($response)}.");
        }

        return $response;
    }

    /** The provider's own message, if it gave one: ": …". */
    protected function said(Response $response): string
    {
        $json = $response->json();
        $text = is_array($json) ? ($json['message'] ?? $json['Message'] ?? $json['error'] ?? $json['statusDescription'] ?? null) : null;

        return is_string($text) && $text !== '' ? ': '.mb_substr($text, 0, 200) : '';
    }

    /** The last nine digits: providers write the same number with or without the country code. */
    protected static function tail(string $number): string
    {
        return substr(preg_replace('/\D/', '', $number), -9);
    }

    /** A provider's word for a message's state, as delivered, failed or not known yet. */
    public static function state(?string $word): ?string
    {
        $word = strtolower(trim((string) $word));

        return match (true) {
            in_array($word, ['delivered', 'delivrd', 'read'], true) => 'delivered',
            in_array($word, ['failed', 'undelivered', 'undeliverable', 'rejected', 'expired', 'error', 'canceled', 'cancelled'], true) => 'failed',
            default => null,
        };
    }

    /** @param list<array{to: string, text: string}> $batch @return array<string, array<int, string>> text => [index => number] */
    protected static function byText(array $batch): array
    {
        $groups = [];
        foreach ($batch as $i => $one) {
            $groups[$one['text']][$i] = $one['to'];
        }

        return $groups;
    }
}
