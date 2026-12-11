<?php

namespace App\Domain\Media;

use App\Models\MediaSetting;
use App\Models\PodcastEpisode;
use App\Models\Sermon;
use App\Models\User;
use App\Security\Authorizer;
use Aws\Exception\AwsException;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use ZionEX\Platform\Audit\Actor;
use ZionEX\Platform\Audit\Recorder;
use ZionEX\Platform\Support\Words;

/**
 * Where podcast audio and recordings live (part 10): on this server, or in the church's own cloud storage (Amazon S3
 * or any S3-compatible service: Cloudflare R2, Backblaze B2, Wasabi, DigitalOcean Spaces, SeaweedFS, Garage). Each file records
 * where it is, so changing where new files go never breaks an address. Zoe's addresses stay the same either way: a
 * file in the cloud is answered with a time-limited link to it, so the listener's app or the viewer's browser fetches
 * it from the cloud, not through the church's server.
 */
final class MediaFiles
{
    public const DISK = 'zoe-cloud';

    /** How long a link to a file in the cloud works: long enough to listen to or watch a whole service, with pauses. */
    public const LINK_HOURS = 6;

    public function __construct(private readonly Recorder $recorder, private readonly Authorizer $authz) {}

    public function settings(string $churchId): MediaSetting
    {
        return MediaSetting::query()->find($churchId) ?? new MediaSetting(['church_id' => $churchId]);
    }

    /**
     * Where new files go, and the cloud storage's details. A secret left empty keeps the one saved; the details stay
     * when new files go back to this server, because files already in the cloud are still served from there.
     *
     * @param  array<string, mixed>  $d  file_storage, keys
     */
    public function saveStorage(User $by, array $d): MediaSetting
    {
        $this->mustWide($by);
        $s = $this->settings($by->church_id);
        $where = (string) ($d['file_storage'] ?? $s->file_storage);
        if (! in_array($where, ['server', 'cloud'], true)) {
            throw new MediaException('Choose this server or the cloud storage.');
        }
        $keys = (array) ($s->cloud_credentials ?? []);
        foreach (array_keys(MediaSetting::CLOUD_KEYS) as $k) {
            if (! array_key_exists($k, (array) ($d['keys'] ?? []))) {
                continue;
            }
            $v = trim((string) $d['keys'][$k]);
            // Plain details may be emptied (the address, for Amazon S3); a secret left empty keeps the saved one.
            if ($v !== '' || in_array($k, MediaSetting::CLOUD_PLAIN, true)) {
                $keys[$k] = mb_substr($v, 0, 500);
            }
        }
        $keys['endpoint'] = rtrim((string) ($keys['endpoint'] ?? ''), '/');
        if ($keys['endpoint'] !== '') {
            $scheme = strtolower((string) parse_url($keys['endpoint'], PHP_URL_SCHEME));
            $local = in_array(parse_url($keys['endpoint'], PHP_URL_HOST), ['localhost', '127.0.0.1'], true);
            if (filter_var($keys['endpoint'], FILTER_VALIDATE_URL) === false || ! in_array($scheme, $local ? ['https', 'http'] : ['https'], true)) {
                throw new MediaException('The service address starts with https://, such as https://<account>.r2.cloudflarestorage.com. Leave it empty for Amazon S3.');
            }
        }
        if (($keys['bucket'] ?? '') !== '' && ! preg_match('/^[a-z0-9][a-z0-9.\-]{1,61}[a-z0-9]$/', $keys['bucket'])) {
            throw new MediaException('A bucket name has 3 to 63 small letters, digits, dots and dashes, as the storage service shows it.');
        }
        $s->fill(['file_storage' => $where, 'cloud_credentials' => array_filter($keys, fn ($v) => $v !== '') ?: null]);
        if ($where === 'cloud' && ! $s->cloudReady()) {
            throw new MediaException('Fill in the region, the bucket and both keys before choosing the cloud storage.');
        }
        Storage::forgetDisk(self::DISK);

        return $this->recorder->transaction(fn () => $this->recorder->save($by->actor(), $s, 'media.file_storage_changed'));
    }

    /**
     * Try the cloud storage as Zoe will use it: write a small file, read it back, fetch it through a time-limited link
     * (as listeners will), and remove it.
     */
    public function checkStorage(User $by): string
    {
        $this->mustWide($by);
        $cloud = $this->cloud($this->settings($by->church_id));
        $path = 'zoe-check/'.Str::random(16).'.txt';
        $body = 'ZionEX Zoe checked this storage at '.now()->toIso8601String();
        try {
            $cloud->put($path, $body);
            if ($cloud->get($path) !== $body) {
                throw new MediaException('The cloud storage gave back something other than the test file.');
            }
            $link = $cloud->temporaryUrl($path, now()->addMinutes(5));
        } catch (MediaException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw $this->failed($e, 'writing a test file');
        }
        try {
            $got = Http::timeout(20)->get($link);
        } catch (Throwable) {
            $got = null;
        }
        try {
            $cloud->delete($path);
        } catch (Throwable) {
            // The test file is tiny; failing to remove it is not worth failing the check.
        }
        if (! $got?->successful() || $got->body() !== $body) {
            throw new MediaException('The test file was written, but its link did not open (answer '.($got?->status() ?? 'none').'). Check the service address and the region.');
        }

        return 'The cloud storage works: a test file was written, read back, opened through a link and removed.';
    }

    /** How many files are where, for the settings screen. */
    public function summary(string $churchId): array
    {
        $count = fn ($q, string $flag, string $bytes) => ['server' => ['files' => (clone $q)->where($flag, false)->count(), 'bytes' => (int) (clone $q)->where($flag, false)->sum($bytes)],
            'cloud' => ['files' => (clone $q)->where($flag, true)->count(), 'bytes' => (int) (clone $q)->where($flag, true)->sum($bytes)]];
        $a = $count(PodcastEpisode::query()->where('church_id', $churchId)->whereNotNull('audio_path'), 'audio_in_cloud', 'audio_bytes');
        $b = $count(Sermon::query()->where('church_id', $churchId)->whereNotNull('recording_path'), 'recording_in_cloud', 'recording_bytes');

        return ['server' => ['files' => $a['server']['files'] + $b['server']['files'], 'bytes' => $a['server']['bytes'] + $b['server']['bytes']],
            'cloud' => ['files' => $a['cloud']['files'] + $b['cloud']['files'], 'bytes' => $a['cloud']['bytes'] + $b['cloud']['bytes']]];
    }

    /** Move every file to where new files go, after the answer has gone to the person (Zoe needs no queue worker). */
    public function moveFiles(User $by): void
    {
        $this->mustWide($by);
        $s = $this->settings($by->church_id);
        if ($s->file_storage === 'cloud') {
            $this->cloud($s);
        } elseif (! $s->cloudReady()) {
            throw new MediaException('There is no cloud storage set up to move files back from.');
        }
        $lock = Cache::lock($this->lockName($by->church_id), 10);
        if (! $lock->get()) {
            throw new MediaException('Files are being moved already.');
        }
        $lock->release();
        $this->note($by->church_id, 'Moving files: starting.');
        $church = $by->church_id;
        dispatch(fn () => app(self::class)->moveAll($church))->afterResponse();
    }

    /** Move the files one by one, noting how far it got; a failure stops it and says why. */
    public function moveAll(string $churchId): void
    {
        $lock = Cache::lock($this->lockName($churchId), self::LINK_HOURS * 3600);
        if (! $lock->get()) {
            return;
        }
        try {
            set_time_limit(0);
            $s = $this->settings($churchId);
            $toCloud = $s->file_storage === 'cloud';
            $actor = Actor::system($churchId, 'Zoe', 'queue');
            $files = PodcastEpisode::query()->where('church_id', $churchId)->whereNotNull('audio_path')->where('audio_in_cloud', ! $toCloud)->get()
                ->concat(Sermon::query()->where('church_id', $churchId)->whereNotNull('recording_path')->where('recording_in_cloud', ! $toCloud)->get());
            $where = $toCloud ? 'the cloud storage' : 'this server';
            $done = 0;
            foreach ($files as $f) {
                $episode = $f instanceof PodcastEpisode;
                [$disk, $path, $flag] = $episode ? ['podcast', $f->audio_path, 'audio_in_cloud'] : ['media', $f->recording_path, 'recording_in_cloud'];
                try {
                    $toCloud ? $this->toCloud($s, $disk, $path) : $this->toServer($s, $disk, $path);
                } catch (MediaException $e) {
                    $this->note($churchId, mb_substr('Stopped after moving '.$done.' of '.$files->count().' files to '.$where.': '.$e->getMessage(), 0, 255));

                    return;
                }
                $f->{$flag} = $toCloud;
                $this->recorder->transaction(fn () => $this->recorder->save($actor, $f, $episode ? 'podcast_episode.file_moved' : 'sermon.file_moved'));
                $this->removeQuietly($toCloud ? Storage::disk($disk) : $this->cloud($s), $path);
                $done++;
                $this->note($churchId, 'Moving files: '.$done.' of '.$files->count().' moved to '.$where.'.');
            }
            $this->note($churchId, $done === 0 ? null : 'Moved '.Words::count($done, 'file').' to '.$where.'.');
        } finally {
            $lock->release();
        }
    }

    /** The disk a file lives on: the cloud storage, or the named disk on this server. */
    public function disk(string $churchId, bool $inCloud, string $local): Filesystem
    {
        return $inCloud ? $this->cloud($this->settings($churchId)) : Storage::disk($local);
    }

    /** The file for a listener or viewer: from this server with byte ranges, or a time-limited link to it in the cloud. */
    public function serve(string $churchId, bool $inCloud, string $local, string $path, string $mime, string $cache): Response
    {
        if (! $inCloud) {
            abort_unless(Storage::disk($local)->exists($path), 404);

            return response()->file(Storage::disk($local)->path($path), ['Content-Type' => $mime, 'Accept-Ranges' => 'bytes', 'Cache-Control' => $cache]);
        }
        try {
            $link = $this->cloud($this->settings($churchId))->temporaryUrl($path, now()->addHours(self::LINK_HOURS), ['ResponseContentType' => $mime]);
        } catch (Throwable) {
            abort(404);
        }

        // The link is signed and ends; the answer pointing at it must not be kept longer than a few minutes.
        return redirect()->away($link)->setPrivate()->setMaxAge(300);
    }

    /**
     * Keep an uploaded file where new files go.
     *
     * @return array{0: string, 1: bool} the path, and whether it is in the cloud
     */
    public function store(string $churchId, UploadedFile $file, string $dir, string $name, string $local): array
    {
        $s = $this->settings($churchId);
        if ($s->file_storage !== 'cloud') {
            $path = $file->storeAs($dir, $name, $local);
            if (! $path) {
                throw new MediaException('The file could not be kept on the server: check there is room on its disk.');
            }

            return [$path, false];
        }
        $cloud = $this->cloud($s);
        try {
            $in = fopen($file->getRealPath(), 'rb');
            $cloud->writeStream($dir.'/'.$name, $in);
        } catch (Throwable $e) {
            throw $this->failed($e, 'keeping the file');
        } finally {
            if (isset($in) && is_resource($in)) {
                fclose($in);
            }
        }

        return [$dir.'/'.$name, true];
    }

    /** Copy a file kept on this server into the cloud, its size checked. The caller removes the copy here. */
    public function toCloud(MediaSetting $s, string $local, string $path): void
    {
        $disk = Storage::disk($local);
        $cloud = $this->cloud($s);
        try {
            $in = fopen($disk->path($path), 'rb');
            if ($in === false) {
                throw new MediaException('The file is missing on this server.');
            }
            $cloud->writeStream($path, $in);
            $same = $cloud->size($path) === $disk->size($path);
        } catch (MediaException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw $this->failed($e, 'copying a file there');
        } finally {
            if (isset($in) && is_resource($in)) {
                fclose($in);
            }
        }
        if (! $same) {
            $this->removeQuietly($cloud, $path);
            throw new MediaException('The copy in the cloud storage came out a different size; nothing was removed.');
        }
    }

    /** Bring a file back from the cloud to this server: copied, its size checked. The caller removes the cloud copy. */
    public function toServer(MediaSetting $s, string $local, string $path): void
    {
        $disk = Storage::disk($local);
        $cloud = $this->cloud($s);
        $disk->makeDirectory(dirname($path));
        try {
            $in = $cloud->readStream($path);
            $disk->writeStream($path.'.part', $in);
            $same = $disk->size($path.'.part') === $cloud->size($path);
        } catch (Throwable $e) {
            $disk->delete($path.'.part');
            throw $this->failed($e, 'copying a file back');
        } finally {
            if (isset($in) && is_resource($in)) {
                fclose($in);
            }
        }
        if (! $same) {
            $disk->delete($path.'.part');
            throw new MediaException('The copy on this server came out a different size; nothing was removed.');
        }
        rename($disk->path($path.'.part'), $disk->path($path));
    }

    /** Remove a file wherever it is; a file already gone is fine. */
    public function remove(string $churchId, bool $inCloud, string $local, ?string $path): void
    {
        if (! $path) {
            return;
        }
        try {
            $this->removeQuietly($this->disk($churchId, $inCloud, $local), $path);
        } catch (MediaException) {
            // The cloud storage is no longer set up: nothing Zoe can remove there.
        }
    }

    /** The cloud storage as a Laravel disk, from the church's saved details. */
    public function cloud(MediaSetting $s): Filesystem
    {
        if (! $s->cloudReady()) {
            throw new MediaException('Fill in the cloud storage\'s region, bucket and both keys first.');
        }
        $c = (array) $s->cloud_credentials;
        $endpoint = filled($c['endpoint'] ?? null) ? (string) $c['endpoint'] : null;
        config(['filesystems.disks.'.self::DISK => ['driver' => 's3', 'key' => $c['key'], 'secret' => $c['secret'], 'region' => $c['region'],
            'bucket' => $c['bucket'], 'endpoint' => $endpoint, 'use_path_style_endpoint' => $endpoint !== null, 'throw' => true, 'report' => false,
            'http' => ['connect_timeout' => 15]]]);

        return Storage::disk(self::DISK);
    }

    /** What the storage service said, in words a church administrator can act on. */
    private function failed(Throwable $e, string $doing): MediaException
    {
        $code = null;
        for ($t = $e; $t !== null && $code === null; $t = $t->getPrevious()) {
            $code = $t instanceof AwsException ? ($t->getAwsErrorCode() ?: ($t->getStatusCode() ? 'answer '.$t->getStatusCode() : null)) : null;
        }

        return new MediaException(match (true) {
            in_array($code, ['InvalidAccessKeyId', 'SignatureDoesNotMatch', 'AccessDenied', 'InvalidToken', 'Unauthorized', 'answer 401', 'answer 403'], true) => 'The cloud storage refused the keys while '.$doing.' ('.$code.'). Check both keys, and that they may read and write this bucket.',
            $code === 'NoSuchBucket' => 'The cloud storage has no bucket by that name. Check the bucket, and the service address.',
            in_array($code, ['PermanentRedirect', 'AuthorizationHeaderMalformed', 'IllegalLocationConstraintException'], true) => 'The bucket is in another region ('.$code.'). Check the region.',
            $code !== null => 'The cloud storage refused while '.$doing.' ('.$code.').',
            default => 'Could not reach the cloud storage while '.$doing.'. Check the service address and this server\'s internet connection.',
        });
    }

    private function removeQuietly(Filesystem $disk, string $path): void
    {
        try {
            $disk->delete($path);
        } catch (Throwable) {
            // Left behind: it costs a little room, and no address points at it any more.
        }
    }

    private function note(string $churchId, ?string $note): void
    {
        // Progress, shown on the settings screen: not a change to audit (each file moved is).
        MediaSetting::query()->whereKey($churchId)->update(['storage_note' => $note]);
    }

    private function lockName(string $churchId): string
    {
        return 'zoe-move-files-'.$churchId;
    }

    private function mustWide(User $by): void
    {
        if (! $this->authz->allows($by, 'media.manage')) {
            throw new MediaException('Only someone who runs media for the whole church may change this.');
        }
    }
}
