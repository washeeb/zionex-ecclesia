<?php

namespace App\Domain\Media\Providers;

use App\Domain\Media\MediaException;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * A stream provider Zoe sets live streams up with (part 10b). Each call goes straight to the provider with the
 * church's keys; a refusal becomes a plain message for the person, never the provider's raw reply with keys in it.
 */
abstract class StreamProvider
{
    /** @param array<string, string> $keys */
    public function __construct(protected readonly array $keys) {}

    abstract public function create(string $title, CarbonInterface $startsAt): MadeStream;

    /** Called when the person presses Go live (YouTube needs it; the others start when the video arrives). */
    public function goLive(string $sourceRef, string $providerStreamId): void {}

    /** Called when the person presses End. */
    public function end(string $sourceRef, string $providerStreamId): void {}

    /** The recording's id to keep as a sermon, or null when it is not ready yet. */
    abstract public function recording(string $sourceRef, string $providerStreamId): ?string;

    /** A cheap call that proves the keys work. */
    abstract public function check(): string;

    protected function http(): PendingRequest
    {
        return Http::timeout(30)->connectTimeout(10)->acceptJson()->asJson();
    }

    /** The reply, or a plain refusal naming what the provider said. */
    protected function ok(Response|callable $call, string $doing): Response
    {
        try {
            $r = $call instanceof Response ? $call : $call();
        } catch (Throwable) {
            throw new MediaException($this->unreachable($doing));
        }
        if ($r->failed()) {
            $said = $r->json('errors.0.message') ?? $r->json('error.messages.0') ?? $r->json('error.message') ?? $r->json('error_description')
                ?? (is_string($r->json('error')) ? $r->json('error') : null);
            throw new MediaException(ucfirst($this->name())." refused while {$doing}".($said ? ': '.mb_substr((string) $said, 0, 200) : " (answer {$r->status()})")
                .($r->status() === 401 || $r->status() === 403 ? '. Check the keys in the media settings.' : '.'));
        }

        return $r;
    }

    abstract protected function name(): string;

    protected function unreachable(string $doing): string
    {
        return 'Could not reach '.$this->name()." while {$doing}. Check the internet connection and try again.";
    }
}
