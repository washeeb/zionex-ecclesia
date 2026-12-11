<?php

namespace App\Domain\Media;

/**
 * Where a recording or a live service plays (part 10a): the stream provider's own player, embedded in the church's
 * pages. Staff paste the link or the id they were given; only the id is kept, and the player address is built from
 * it, so nothing pasted is ever put into a page as it was.
 */
final class Player
{
    public const PROVIDERS = ['youtube' => 'YouTube', 'cloudflare' => 'Cloudflare Stream', 'mux' => 'Mux'];

    /** The id from what was pasted. @return array{ref: string, cloudflare_code: ?string} */
    public static function parse(string $provider, string $pasted): array
    {
        $s = trim($pasted);
        $code = null;
        $ref = match ($provider) {
            'youtube' => preg_match('~(?:youtu\.be/|[?&]v=|/(?:embed|live|shorts|v)/)([A-Za-z0-9_-]{11})(?![A-Za-z0-9_-])~', $s, $m) ? $m[1]
                : (preg_match('~^[A-Za-z0-9_-]{11}$~', $s) ? $s : null),
            'cloudflare' => preg_match('~(?:^|/)([a-f0-9]{32})(?:$|[/?])~', $s, $m) ? $m[1] : null,
            'mux' => preg_match('~(?:stream|player|image)\.mux\.com/([A-Za-z0-9]{10,80})~', $s, $m) ? $m[1]
                : (preg_match('~^[A-Za-z0-9]{10,80}$~', $s) ? $s : null),
            default => throw new MediaException('Choose YouTube, Cloudflare Stream or Mux.'),
        };
        if ($ref === null) {
            throw new MediaException(match ($provider) {
                'youtube' => 'Paste the YouTube link (or its 11-character id), such as https://youtu.be/abcDEF12345.',
                'cloudflare' => 'Paste the Cloudflare Stream link, or the 32-character video id.',
                default => 'Paste the Mux playback link, or the playback id.',
            });
        }
        if ($provider === 'cloudflare' && preg_match('~(customer-[a-z0-9]{6,40})\.cloudflarestream\.com~', $s, $m)) {
            $code = $m[1];
        }

        return ['ref' => $ref, 'cloudflare_code' => $code];
    }

    /** The provider's player address for an id, or null when it cannot be built (Cloudflare without the church's address). */
    public static function embed(?string $provider, ?string $ref, ?string $cloudflareCode): ?string
    {
        if (! $provider || ! $ref) {
            return null;
        }

        return match ($provider) {
            'youtube' => 'https://www.youtube-nocookie.com/embed/'.rawurlencode($ref).'?rel=0&modestbranding=1&playsinline=1',
            'cloudflare' => $cloudflareCode ? 'https://'.$cloudflareCode.'.cloudflarestream.com/'.rawurlencode($ref).'/iframe' : null,
            'mux' => 'https://player.mux.com/'.rawurlencode($ref),
            default => null,
        };
    }

    /** The provider's own page for it, to open outside the church's pages. */
    public static function link(?string $provider, ?string $ref, ?string $cloudflareCode): ?string
    {
        return match ($provider) {
            'youtube' => $ref ? 'https://www.youtube.com/watch?v='.rawurlencode($ref) : null,
            'cloudflare' => $ref && $cloudflareCode ? 'https://'.$cloudflareCode.'.cloudflarestream.com/'.rawurlencode($ref).'/watch' : null,
            'mux' => $ref ? 'https://player.mux.com/'.rawurlencode($ref) : null,
            default => null,
        };
    }
}
