<?php

namespace App\Http\Controllers\Api;

use App\Domain\Backup\Backups;
use App\Models\BackupRun;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use ZionEX\Platform\Audit\AuditLog;

/**
 * Backups (part 12b): the list, "Back up now", "Check the newest" and downloading a backup (it stays encrypted, so a
 * copy on a PC or USB drive is safe). Restoring is done on the server (zoe:restore), never from a browser.
 */
final class BackupController
{
    use Concerns;

    public function index(Request $request, Backups $backups): JsonResponse
    {
        $this->must($request, 'backups.manage');
        $runs = BackupRun::query()->latest('started_at')->limit(30)->get();

        return response()->json(['setup' => $backups->setup(), 'runs' => $runs->map(fn (BackupRun $r) => [
            'id' => $r->id, 'file_name' => $r->file_name, 'status' => $r->status, 'started_by' => $r->started_by,
            'started_at' => $r->started_at?->toIso8601String(), 'finished_at' => $r->finished_at?->toIso8601String(), 'size_bytes' => $r->size_bytes,
            'error' => $r->error, 'verified_at' => $r->verified_at?->toIso8601String(), 'verify_result' => $r->verify_result, 'verify_ok' => $r->verify_ok,
            'on_server' => $r->status === 'ok' && is_file($backups->path($r)),
        ])->values()]);
    }

    /** Back up now: answered at once, made after the answer (a large church takes minutes); the list shows it running. */
    public function store(Request $request, Backups $backups): JsonResponse
    {
        $this->must($request, 'backups.manage');
        $me = $this->me($request);
        $actor = $me->actor();
        dispatch(fn () => rescue(fn () => app(Backups::class)->run('Asked for by '.$me->name, $actor), report: false))->afterResponse();

        return response()->json(['started' => true], 202);
    }

    /** Check the newest: also after the answer, since the restore drill takes as long as a restore. */
    public function check(Request $request): JsonResponse
    {
        $this->must($request, 'backups.manage');
        abort_unless(BackupRun::query()->where('status', 'ok')->exists(), 422, 'There is no backup to check yet.');
        $actor = $this->me($request)->actor();
        dispatch(fn () => rescue(fn () => app(Backups::class)->checkLatest(true, $actor), report: false))->afterResponse();

        return response()->json(['started' => true], 202);
    }

    public function download(Request $request, string $id, Backups $backups, AuditLog $audit): BinaryFileResponse
    {
        $this->must($request, 'backups.manage');
        $run = BackupRun::query()->where('status', 'ok')->findOrFail($id);
        $file = $backups->path($run);
        abort_unless(is_file($file), 404, 'That backup is no longer on the server.');
        $audit->recordRef($this->me($request)->actor(), 'backup.downloaded', 'backup_run', $run->id, ['file' => $run->file_name]);

        return response()->download($file, $run->file_name, ['Content-Type' => 'application/octet-stream']);
    }
}
