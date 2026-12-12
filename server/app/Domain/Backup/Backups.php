<?php

namespace App\Domain\Backup;

use App\Models\BackupRun;
use App\Models\Church;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;
use ZionEX\Platform\Audit\Actor;
use ZionEX\Platform\Audit\AuditLog;
use ZionEX\Platform\Backup\BackupArchive;
use ZionEX\Platform\Backup\BackupException as EngineException;
use ZionEX\Platform\Backup\PgTools;

/**
 * Backups of the whole installation (part 12b, owner 2026-12-12: free), with the platform's engine, as in the Suite.
 *
 * A backup holds the database, the server's .env (its keys read encrypted data and check the audit trail after a
 * restore) and the files in storage/app (podcast audio, recordings, photos, logos), sealed with the backup passphrase.
 * One is made every night; the newest few stay on the server; each week the newest is checked by restoring it into a
 * scratch database. They work while the licence is view only, since they protect the church's data.
 */
final class Backups
{
    /** Tables whose row counts each backup records and the restore drill compares. */
    public const COUNTED = ['churches', 'church_units', 'users', 'members', 'households', 'attendances', 'gifts', 'finance_entries', 'events', 'audit_events'];

    public function __construct(private readonly AuditLog $audit) {}

    /** Make a backup now. $by says who or what asked, for the list. */
    public function run(string $by = 'Nightly backup', ?Actor $actor = null): BackupRun
    {
        $lock = Cache::lock('zoe-backup', 3600);
        if (! $lock->get()) {
            throw new BackupException('A backup is already being made. Wait for it to finish.');
        }
        $base = Str::slug((string) config('zoe.name', 'zoe')).'-'.Str::slug((string) config('zionex.node_id', 'hq')).'-'.now()->format('Ymd-His');
        // Two backups in the same second (one asked for while the nightly one ends) get -2, -3: the names stay unique.
        $name = $base.'.synbak';
        for ($n = 2; BackupRun::query()->where('file_name', $name)->exists(); $n++) {
            $name = "{$base}-{$n}.synbak";
        }
        $run = BackupRun::query()->create(['file_name' => $name, 'status' => 'running', 'started_by' => mb_substr($by, 0, 120), 'started_at' => now()]);
        try {
            $made = $this->archive()->make($this->localDir().DIRECTORY_SEPARATOR.$name, $this->passphrase(), $this->work($run->id), [
                'files_dir' => storage_path('app'), 'skip' => $this->skipped(), 'env_file' => app()->environmentFilePath(), 'counted' => self::COUNTED,
                'manifest' => ['app' => config('zoe.name'), 'node' => config('zionex.node_id')],
            ]);
            $run->forceFill(['status' => 'ok', 'size_bytes' => $made['size'], 'sha256' => $made['sha256'], 'finished_at' => now()])->save();
            $this->pruneLocal();
            $this->log($actor, 'backup.made', $run, ['file' => $name, 'size_bytes' => $made['size']]);
        } catch (Throwable $e) {
            $said = $e instanceof EngineException ? $e->getMessage() : 'The backup failed: '.Str::limit($e->getMessage(), 200);
            $run->forceFill(['status' => 'failed', 'error' => Str::limit($said, 250), 'finished_at' => now()])->save();
            $this->log($actor, 'backup.failed', $run, ['error' => Str::limit($said, 200)]);

            throw new BackupException($said);
        } finally {
            $lock->release();
        }

        return $run;
    }

    /** Check the newest backup on the server: it reads back and, with $drill, restores into a scratch database with the same counts. */
    public function checkLatest(bool $drill = true, ?Actor $actor = null): BackupRun
    {
        $run = BackupRun::query()->where('status', 'ok')->latest('started_at')->first() ?? throw new BackupException('There is no backup to check yet.');
        $file = $this->path($run);
        $ok = false;
        try {
            $v = $this->archive()->verify($file, $this->passphrase(), $this->work('check-'.Str::random(6)));
            $result = 'Reads back: '.count($v['manifest']['counts'] ?? []).' tables counted';
            $ok = true;
            if ($drill) {
                try {
                    $d = $this->archive()->drill($file, $this->passphrase(), $this->work('drill-'.Str::random(6)));
                    $ok = $d['ok'];
                    $result = $d['ok'] ? 'Restore drill passed: every counted table matches'
                        : 'Restore drill: counts differ, '.collect($d['counts'])->filter(fn ($c) => $c[0] !== $c[1])->map(fn ($c, $t) => "{$t} {$c[0]} → {$c[1]}")->implode(', ');
                } catch (EngineException $e) {
                    $result .= '; restore drill not run: '.$e->getMessage();
                }
            }
        } catch (EngineException $e) {
            $result = 'Failed: '.$e->getMessage();
        }
        $run->forceFill(['verified_at' => now(), 'verify_result' => Str::limit($result, 250), 'verify_ok' => $ok])->save();
        $this->log($actor, 'backup.checked', $run, ['result' => Str::limit($result, 200)]);

        return $run;
    }

    /**
     * Put a backup back (replaces the whole database and the files). Zoe is in maintenance mode meanwhile; the backup's
     * .env is written next to the current one as .env.from-backup, to compare keys. Only from the command line.
     *
     * @return array<string, mixed> the backup's manifest
     */
    public function restore(string $file): array
    {
        Artisan::call('down', ['--retry' => 60]);
        try {
            $manifest = $this->archive()->restore($file, $this->passphrase(), $this->work('restore-'.Str::random(6)), storage_path('app'), app()->environmentFilePath().'.from-backup');
        } catch (EngineException $e) {
            throw new BackupException($e->getMessage());
        } finally {
            Artisan::call('up');
        }
        // The restored database has its own list of backups; the file just used is on the server either way.
        $this->log(null, 'backup.restored', null, ['file' => basename($file), 'made_at' => $manifest['created_at'] ?? null]);

        return $manifest;
    }

    /** Where a backup's file is on the server. */
    public function path(BackupRun $run): string
    {
        return $this->localDir().DIRECTORY_SEPARATOR.$run->file_name;
    }

    /** What the Backups page shows about the set-up: passphrase, PostgreSQL's tools, where the files are. @return array<string, mixed> */
    public function setup(): array
    {
        try {
            $tools = $this->pg()->version();
        } catch (EngineException) {
            $tools = null;
        }

        return ['passphrase_set' => mb_strlen($this->passphrase()) >= 12, 'tools' => $tools, 'folder' => $this->localDir(), 'time' => (string) config('backup.time'),
            'keep' => (int) config('backup.keep_local')];
    }

    public function localDir(): string
    {
        $dir = (string) config('backup.local_dir');
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }

        return $dir;
    }

    /** The folders in storage/app that stay out of a backup: the backups themselves and work files. @return list<string> */
    private function skipped(): array
    {
        $out = ['tmp'];
        $app = str_replace('\\', '/', rtrim(storage_path('app'), '\\/')).'/';
        $dir = str_replace('\\', '/', rtrim($this->localDir(), '\\/')).'/';
        if (str_starts_with($dir, $app)) {
            $out[] = rtrim(substr($dir, strlen($app)), '/');
        }

        return $out;
    }

    private function pruneLocal(): void
    {
        $keep = max(1, (int) config('backup.keep_local'));
        $files = glob($this->localDir().DIRECTORY_SEPARATOR.'*.synbak') ?: [];
        usort($files, fn ($a, $b) => BackupArchive::newestFirst(basename($a), basename($b)));
        foreach (array_slice($files, $keep) as $old) {
            @unlink($old);
        }
    }

    private function passphrase(): string
    {
        $p = (string) config('backup.passphrase');
        if (mb_strlen($p) < 12) {
            throw new BackupException('There is no backup passphrase yet. Run php artisan zoe:backup:key on the server, then write the passphrase down and keep it away from the server.');
        }

        return $p;
    }

    private function archive(): BackupArchive
    {
        return new BackupArchive($this->pg());
    }

    private function pg(): PgTools
    {
        $c = config('database.connections.pgsql');

        return new PgTools(['host' => $c['host'], 'port' => $c['port'], 'database' => $c['database'], 'username' => $c['username'], 'password' => $c['password'] ?? ''],
            (string) config('backup.pg_bin'));
    }

    private function work(string $id): string
    {
        return $this->localDir().DIRECTORY_SEPARATOR.'work-'.$id;
    }

    private function log(?Actor $actor, string $action, ?BackupRun $run, array $changes): void
    {
        $church = Church::query()->first();
        if (! $church) {
            return; // before the church is set up there is no audit trail to write to
        }
        $this->audit->recordRef($actor ?? Actor::system($church->id, 'Backups', 'system'), $action, 'backup_run', $run?->id, $changes);
    }
}
