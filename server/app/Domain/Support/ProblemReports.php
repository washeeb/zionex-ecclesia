<?php

namespace App\Domain\Support;

use App\Domain\Staff\StaffService;
use App\Models\ProblemReport;
use App\Models\User;
use App\Notifications\ProblemReported;
use App\Security\Authorizer;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Throwable;
use ZionEX\Platform\Audit\Recorder;

/**
 * "Report a problem" from the back office: kept for SyncLytics support with the page, the browser and a picture of
 * the screen, and the support account's bell rings. A problem can be reported even while the licence is read-only
 * (that is when people most need help), so this writes its audit row and outbox event itself, without the licence
 * guard. The super admin or an owner may also switch the support account on so support can look.
 */
final class ProblemReports
{
    public function __construct(private readonly Recorder $recorder, private readonly StaffService $staff, private readonly Authorizer $authz) {}

    /** @return array{report: ProblemReport, message: string} */
    public function report(User $by, string $message, ?string $page, ?string $browser, ?UploadedFile $screenshot, bool $letSupportConnect): array
    {
        $path = $screenshot?->store('problem-reports', 'local');
        try {
            $report = DB::transaction(function () use ($by, $message, $page, $browser, $path, $letSupportConnect) {
                $report = new ProblemReport(['church_id' => $by->church_id, 'user_id' => $by->id, 'message' => $message, 'page' => $page,
                    'browser' => $browser, 'screenshot_path' => $path, 'let_support_connect' => $letSupportConnect]);
                $changes = Recorder::diff($report);
                $report->save();
                $this->recorder->audit->record($by->actor(), 'support.problem_reported', $report, $changes);
                $this->recorder->outbox->publish($by->actor(), $report, 'support.problem_reported', ['changes' => array_keys($changes)]);

                return $report;
            });
        } catch (Throwable $e) {
            if ($path) {
                Storage::disk('local')->delete($path);
            }
            throw $e;
        }

        $support = User::query()->where('church_id', $by->church_id)
            ->whereHas('roleAssignments', fn ($q) => $q->whereHas('role', fn ($r) => $r->where('key', 'support')))->get();
        $note = '';
        if ($letSupportConnect) {
            $note = $this->switchSupportOn($by, $support);
        }
        Notification::send($support->where('is_active', true), new ProblemReported($by->name, $message, $page));

        return ['report' => $report, 'message' => 'Sent to SyncLytics support with the page you were on. '.$note
            .'For anything urgent, contact '.config('ecclesia.vendor_contact').'.'];
    }

    /** Whether this person may let support in: the super admin or an owner, when the support account is there and switched off. */
    public function canLetSupportConnect(User $by): bool
    {
        return $this->authz->rank($by) >= 80
            && User::query()->where('church_id', $by->church_id)->where('is_active', false)
                ->whereHas('roleAssignments', fn ($q) => $q->whereHas('role', fn ($r) => $r->where('key', 'support')))->exists();
    }

    private function switchSupportOn(User $by, $support): string
    {
        $closed = $support->firstWhere('is_active', false);
        if (! $closed || $this->authz->rank($by) < 80) {
            return '';
        }
        try {
            $this->staff->reopen($by, $closed);

            return 'The support account is switched on so support can look; switch it off under Staff when the problem is solved. ';
        } catch (Throwable $e) {
            return 'The support account could not be switched on ('.$e->getMessage().'). ';
        }
    }
}
