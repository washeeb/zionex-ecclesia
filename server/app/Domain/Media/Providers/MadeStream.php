<?php

namespace App\Domain\Media\Providers;

/** What a provider gave back for a new live stream. */
final class MadeStream
{
    public function __construct(
        public readonly string $sourceRef, // what the player plays (Cloudflare live input, Mux playback id, YouTube video)
        public readonly string $providerStreamId, // what Zoe asks the provider about later
        public readonly string $ingestUrl,
        public readonly string $streamKey,
        public readonly ?string $cloudflareCode = null,
    ) {}
}
