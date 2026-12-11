<?php

namespace App\Domain\Media\Providers;

use App\Domain\Media\MediaException;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;
use Throwable;
use ZionEX\Platform\Support\Words;

/**
 * The church's own media server (part 10d): MediaMTX next to Zoe. The streaming software sends RTMP to it; it asks
 * Zoe (POST /media/own/auth) whether each key may publish and each viewer may watch; viewers get its player page;
 * the recording is fetched back into Zoe afterwards. Zoe talks to it as user "zoe" with a token only Zoe and the
 * media server's checks know.
 */
final class OwnServer extends StreamProvider
{
    public function create(string $title, CarbonInterface $startsAt): MadeStream
    {
        $name = Str::lower(Str::random(16));
        $path = 'live/'.$name;

        // The streaming software joins server and key: rtmp://host/live + name?user=zoe&pass=key = path live/name.
        return new MadeStream($path, $path, rtrim($this->keys['rtmp_url'], '/').'/live', $name.'?user=zoe&pass='.bin2hex(random_bytes(16)));
    }

    /** The secret part of a stream key, as made above. */
    public static function secretOf(?string $streamKey): ?string
    {
        if (! $streamKey || ! str_contains($streamKey, '?')) {
            return null;
        }
        parse_str((string) substr($streamKey, strpos($streamKey, '?') + 1), $q);

        return is_string($q['pass'] ?? null) && $q['pass'] !== '' ? $q['pass'] : null;
    }

    public function recording(string $sourceRef, string $providerStreamId): ?string
    {
        return $this->span($sourceRef) ? $sourceRef : null;
    }

    public function check(): string
    {
        $r = $this->ok(fn () => $this->own()->get(rtrim($this->keys['api_url'], '/').'/v3/paths/list'), 'checking it');
        $n = (int) ($r->json('itemCount') ?? count((array) $r->json('items')));

        return 'The media server answered: '.Words::count($n, 'stream').' coming in now.';
    }

    /**
     * Fetch the whole recording of a path into a file, as one MP4. Returns its size in bytes.
     */
    public function download(string $path, string $file): int
    {
        $span = $this->span($path) ?? throw new MediaException('The media server has no recording of it. Check that recording is on (record: yes) and that it was not deleted.');
        [$start, $seconds] = $span;
        $url = rtrim($this->keys['playback_url'], '/').'/get?'.http_build_query(['path' => $path, 'start' => $start, 'duration' => $seconds, 'format' => 'mp4']);
        try {
            $r = $this->own()->timeout(3 * 3600)->accept('*/*')->sink($file)->get($url);
        } catch (Throwable) {
            @unlink($file);
            throw new MediaException('Could not reach the media server while fetching the recording. Try again.');
        }
        if ($r->failed() || ! is_file($file) || filesize($file) === 0) {
            @unlink($file);
            throw new MediaException("The media server refused while fetching the recording (answer {$r->status()}).");
        }

        return (int) filesize($file);
    }

    /** @return array{0: string, 1: float}|null where the recording starts and how many seconds it runs, gaps included */
    private function span(string $path): ?array
    {
        try {
            $r = $this->own()->get(rtrim($this->keys['playback_url'], '/').'/list', ['path' => $path]);
        } catch (Throwable) {
            throw new MediaException('Could not reach the media server while looking for the recording. Check that MediaMTX is running, that its playback server is on (playback: yes), and the recordings address.');
        }
        if ($r->status() === 404) {
            return null;
        }
        $this->ok($r, 'looking for the recording');
        $parts = collect((array) $r->json())->filter(fn ($p) => is_array($p) && isset($p['start'], $p['duration']));
        if ($parts->isEmpty()) {
            return null;
        }
        $first = $parts->sortBy(fn ($p) => CarbonImmutable::parse($p['start'])->getTimestampMs())->first();
        $from = CarbonImmutable::parse($first['start']);
        $to = $parts->map(fn ($p) => CarbonImmutable::parse($p['start'])->addMilliseconds((int) round((float) $p['duration'] * 1000)))->max();

        return [(string) $first['start'], round($from->diffInMilliseconds($to) / 1000, 3)];
    }

    private function own()
    {
        return $this->http()->withBasicAuth('zoe', (string) $this->keys['token']);
    }

    protected function name(): string
    {
        return 'the media server';
    }

    protected function unreachable(string $doing): string
    {
        return "Could not reach the media server while {$doing}. Check that MediaMTX is running, that its control API is on (api: yes), and the control address.";
    }
}
