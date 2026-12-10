<?php

namespace App\Domain\Payments\Gateways;

use App\Domain\Payments\PaymentException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/** What the providers share: one way to call them, and plain words for what went wrong. */
abstract class HttpPaymentGateway implements PaymentGateway
{
    abstract protected function name(): string;

    protected function http(): PendingRequest
    {
        return Http::timeout(30)->connectTimeout(10)->acceptJson()->asJson();
    }

    protected function call(callable $request): Response
    {
        try {
            $response = $request($this->http());
        } catch (ConnectionException) {
            throw new PaymentException("{$this->name()} could not be reached. Please try again in a moment.");
        }
        if ($response->status() === 401 || $response->status() === 403) {
            throw new PaymentException("{$this->name()} did not accept the church's keys{$this->said($response)}. The church needs to check its payment settings.");
        }
        if ($response->failed()) {
            throw new PaymentException("{$this->name()} refused the payment{$this->said($response)}.");
        }

        return $response;
    }

    protected function said(Response $response): string
    {
        $json = $response->json();
        $text = is_array($json) ? ($json['message'] ?? $json['Message'] ?? $json['error'] ?? null) : null;

        return is_string($text) && $text !== '' ? ': '.mb_substr($text, 0, 200) : '';
    }

    /** "12.50" or 12.5 (main units) → 1250. */
    protected static function minor(mixed $amount): ?int
    {
        return is_numeric($amount) ? (int) round(((float) $amount) * 100) : null;
    }

    protected static function major(int $minor): string
    {
        return number_format($minor / 100, 2, '.', '');
    }

    /** A provider's word for how it was paid, as momo, card or bank. */
    protected static function channel(?string $word): ?string
    {
        $w = strtolower((string) $word);

        return match (true) {
            $w === '' => null,
            str_contains($w, 'mobile') || str_contains($w, 'momo') => 'momo',
            str_contains($w, 'card') => 'card',
            str_contains($w, 'bank') || str_contains($w, 'transfer') || str_contains($w, 'ussd') => 'bank',
            default => null,
        };
    }
}
