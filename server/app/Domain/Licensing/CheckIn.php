<?php

namespace App\Domain\Licensing;

use App\Models\Church;
use App\Models\ChurchUnit;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;
use ZionEX\Platform\Audit\Actor;
use ZionEX\Platform\Audit\AuditLog;
use ZionEX\Platform\Licensing\MachineFingerprint;
use ZionEX\Platform\Licensing\Signer;

/**
 * The daily check-in with SyncLytics' licence server (part 12a, the same server and answer as the Suite's). Zoe says
 * which licence and installation it is, its build and version, whether its guarded files are untouched, and how much
 * it uses. The signed answer says whether the licence still stands, may carry a renewed key, and names the newest
 * version of Zoe (owner 2026-12-12: an "update available" notice besides the signed release ZIP).
 */
final class CheckIn
{
    public const LATEST = 'latest_release';

    public function __construct(private readonly Licence $licence, private readonly AuditLog $audit) {}

    public function report(): array
    {
        $m = ReleaseManifest::check();
        $s = $this->licence->status();

        return [
            'license_id' => $s['license_id'], 'installation_id' => Licence::installationId(), 'fingerprint' => MachineFingerprint::get(),
            'product' => (string) config('zoe.product'), 'build_id' => $m['build_id'], 'tampered' => ! $m['ok'], 'problems' => array_slice($m['problems'], 0, 20),
            'counts' => ['branches' => ChurchUnit::query()->where('level', 'assembly')->where('is_active', true)->count(), 'devices' => 0,
                'users' => User::query()->where('is_active', true)->count()],
            'version' => $m['version'], 'nonce' => Str::random(24), 'sent_at' => now()->toIso8601String(),
        ];
    }

    /** @return array{ok: bool, status: ?string, message: string} */
    public function run(): array
    {
        $row = DB::table('licenses')->where('is_current', true)->orderByDesc('activated_at')->first();
        $url = $this->licence->status()['checkin_url'] ?? null;
        $church = Church::query()->first();
        if (! $row || ! $url || ! $church) {
            return ['ok' => false, 'status' => null, 'message' => 'Nothing to check in: no licence, or its key names no licence server.'];
        }
        $report = $this->report();
        try {
            $res = Http::timeout(20)->acceptJson()->post(rtrim($url, '/').'/api/license/checkin', $report)->json();
        } catch (Throwable) {
            return ['ok' => false, 'status' => null, 'message' => 'The licence server could not be reached. Zoe tries again tomorrow.'];
        }
        $answer = is_array($res) ? ($res['answer'] ?? null) : null;
        $keys = Licence::trustedKeys();
        $kid = (string) ($res['kid'] ?? '');
        if (! is_array($answer) || ($answer['nonce'] ?? null) !== $report['nonce'] || ($answer['license_id'] ?? null) !== $report['license_id']
            || ! isset($keys[$kid]) || ! Signer::verify($answer, (string) ($res['sig'] ?? ''), $keys[$kid])) {
            return ['ok' => false, 'status' => null, 'message' => 'The licence server\'s answer could not be verified.'];
        }
        $status = (string) ($answer['status'] ?? '');
        $actor = Actor::system($church->id, 'Licence check-in', 'system');
        Licence::bypass(function () use ($row, $answer, $status, $actor) {
            DB::transaction(function () use ($row, $answer, $status, $actor) {
                DB::table('licenses')->where('id', $row->id)->update(['last_checkin_at' => now(), 'checkin_status' => mb_substr($status, 0, 20),
                    'checkin_message' => isset($answer['message']) ? mb_substr((string) $answer['message'], 0, 255) : null,
                    'revoked_at' => $status === 'revoked' ? ($row->revoked_at ?? now()) : null, 'updated_at' => now()]);
                $this->remember($answer['latest'] ?? null);
                $this->audit->recordRef($actor, 'licence.checked_in', 'license', $row->id, ['status' => [$row->checkin_status, $status]]);
            });
            Licence::forget();
            if (! empty($answer['license_key']) && $status === 'active') {
                $this->licence->activate($actor, (string) $answer['license_key']); // a renewal SyncLytics issued
            }
        });
        Licence::forget();

        return ['ok' => true, 'status' => $status, 'message' => (string) ($answer['message'] ?? 'Licence confirmed.')];
    }

    /** The newest version, when it is newer than this copy (a development copy is never told). @return ?array{version: string, released_on: ?string, notes: ?string} */
    public static function update(): ?array
    {
        $raw = DB::table('system_meta')->where('key', self::LATEST)->value('value');
        $latest = $raw ? json_decode((string) $raw, true) : null;
        $mine = ReleaseManifest::version();
        if (! is_array($latest) || $mine === 'dev' || ! version_compare((string) $latest['version'], $mine, '>')) {
            return null;
        }

        return $latest;
    }

    private function remember(mixed $latest): void
    {
        if (! is_array($latest) || ! is_string($latest['version'] ?? null) || ! preg_match('/^\d+\.\d+\.\d+$/', $latest['version'])) {
            DB::table('system_meta')->where('key', self::LATEST)->delete();

            return;
        }
        $keep = ['version' => $latest['version'], 'released_on' => is_string($latest['released_on'] ?? null) ? mb_substr($latest['released_on'], 0, 10) : null,
            'notes' => is_string($latest['notes'] ?? null) ? mb_substr($latest['notes'], 0, 2000) : null];
        DB::table('system_meta')->updateOrInsert(['key' => self::LATEST], ['value' => json_encode($keep), 'updated_at' => now()]);
    }
}
