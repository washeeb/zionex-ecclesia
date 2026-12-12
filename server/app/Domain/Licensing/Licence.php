<?php

namespace App\Domain\Licensing;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;
use ZionEX\Platform\Audit\Actor;
use ZionEX\Platform\Audit\AuditLog;
use ZionEX\Platform\Licensing\InstallationCode;
use ZionEX\Platform\Licensing\LicenceContext;
use ZionEX\Platform\Licensing\LicenceRules;
use ZionEX\Platform\Licensing\LicenseException;
use ZionEX\Platform\Licensing\LicenseKey;
use ZionEX\Platform\Licensing\MachineFingerprint;
use ZionEX\Platform\Licensing\Signer;

/**
 * This installation's licence: the platform's rules with Zoe's product, names and records. States as in the
 * Suite: unlicensed, active, warning, grace, read_only (view only, nothing changed; nothing is ever deleted).
 *
 * Paid extras (giving, projects, inventory, media, member_app) open only when the licence names them.
 */
final class Licence
{
    private static ?array $memo = null;

    private static int $bypass = 0;

    /** Run something the licence must never block (installing, activating). */
    public static function bypass(callable $fn): mixed
    {
        self::$bypass++;
        try {
            return $fn();
        } finally {
            self::$bypass--;
        }
    }

    public static function forget(): void
    {
        self::$memo = null;
    }

    /** The recorder's guard: refuse every change while read-only. */
    public function assertWritable(): void
    {
        if (self::$bypass > 0) {
            return;
        }
        $s = $this->status();
        if ($s['read_only']) {
            throw new LicenseException((string) $s['message'], $s['state'] === 'unlicensed' ? 'license_missing' : 'license_read_only');
        }
    }

    /** A paid extra: only when the licence names it ("all features" does not include extras). */
    public function hasExtra(string $extra): bool
    {
        return in_array($extra, $this->status()['features'] ?? [], true);
    }

    /** Refuse going over a licensed count. Assemblies count against "branches". */
    public function assertWithin(string $limit, int $current, string $what): void
    {
        $max = $this->status()['limits'][$limit] ?? null;
        if ($max !== null && $current >= (int) $max) {
            throw new LicenseException("Your licence allows {$max} {$what}. Contact ".config('zoe.vendor_contact').' to add more.', 'license_limit');
        }
    }

    public static function installationId(): ?string
    {
        return DB::table('system_meta')->where('key', 'installation_id')->value('value');
    }

    public static function installationCode(): string
    {
        return InstallationCode::make((string) self::installationId(), MachineFingerprint::get(), ReleaseManifest::check()['build_id']);
    }

    /** @return array<string, string> */
    public static function trustedKeys(): array
    {
        $keys = (array) config('zoe.license.public_keys');
        if (! app()->isProduction() && config('zoe.license.dev_public_key')) {
            $keys['dev'] = config('zoe.license.dev_public_key');
        }

        return Signer::keys($keys);
    }

    /** Enter a key: checked, tied to this installation, then it replaces the current one. */
    public function activate(Actor $actor, string $key): array
    {
        $p = LicenseKey::verify($key, self::trustedKeys(), config('zoe.vendor'));
        if (($p['installation_id'] ?? null) !== self::installationId()) {
            throw new LicenseException('This licence key is for a different installation. Send '.config('zoe.vendor').' this installation\'s code (licence:status shows it).');
        }
        if (($p['product'] ?? 'zionex') !== config('zoe.product')) {
            $name = config('zoe.products.'.($p['product'] ?? 'zionex')) ?? $p['product'];
            throw new LicenseException("This licence key is for {$name}, not ".config('zoe.name').'. Ask '.config('zoe.vendor_contact').' for the key for this software.');
        }

        return self::bypass(fn () => DB::transaction(function () use ($actor, $key, $p) {
            DB::table('licenses')->where('is_current', true)->update(['is_current' => false, 'updated_at' => now()]);
            $id = (string) Str::uuid7();
            DB::table('licenses')->insert(['id' => $id, 'license_id' => $p['license_id'], 'license_key' => preg_replace('/\s+/', '', $key), 'is_current' => true,
                'activated_at' => now(), 'activated_by' => $actor->id, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('system_meta')->where('key', 'moved_detected_at')->delete();
            app(AuditLog::class)->recordRef($actor, 'licence.activated', 'license', $id, ['license_id' => [null, $p['license_id']], 'expires_at' => [null, $p['expires_at']]]);
            self::forget();

            return $p;
        }));
    }

    /**
     * @return array{state: string, read_only: bool, message: ?string, license_id: ?string, short: ?string, customer: ?string, expires_at: ?string,
     *               days_left: ?int, limits: array, features: ?array, modules: ?array, checkin_url: ?string, product: ?string, edition: ?string}
     */
    public function status(): array
    {
        if (self::$memo !== null && self::$memo[0] > microtime(true)) {
            return self::$memo[1];
        }
        $status = $this->compute();
        self::$memo = [microtime(true) + 60, $status];

        return $status;
    }

    private function compute(): array
    {
        $base = ['license_id' => null, 'short' => null, 'customer' => null, 'expires_at' => null, 'days_left' => null, 'limits' => [], 'features' => null,
            'modules' => null, 'checkin_url' => null, 'product' => null, 'edition' => null];
        $contact = config('zoe.vendor_contact');
        try {
            $row = DB::table('licenses')->where('is_current', true)->orderByDesc('activated_at')->first();
        } catch (Throwable) {
            return ['state' => 'unlicensed', 'read_only' => true, 'message' => 'The licence tables are missing; run the database migrations.'] + $base;
        }
        if (! $row) {
            return ['state' => 'unlicensed', 'read_only' => true, 'message' => "This installation is not activated. Enter the licence key from {$contact}."] + $base;
        }
        try {
            $p = LicenseKey::verify($row->license_key, self::trustedKeys(), config('zoe.vendor'));
        } catch (LicenseException $e) {
            return ['state' => 'read_only', 'read_only' => true, 'message' => $e->getMessage()] + $base;
        }

        $meta = fn (string $k) => DB::table('system_meta')->where('key', $k)->value('value');
        $at = fn (?string $v) => $v ? Carbon::parse($v)->toDateTimeImmutable() : null;
        $s = LicenceRules::evaluate($p, new LicenceContext(
            now: now()->toDateTimeImmutable(), product: config('zoe.product'), appName: config('zoe.name'),
            vendor: config('zoe.vendor'), vendorContact: $contact, productNames: config('zoe.products'),
            moduleNames: config('zoe.modules') + config('zoe.paid_extras'),
            installationId: self::installationId(), fingerprint: MachineFingerprint::get(),
            movedSince: $at($meta('moved_detected_at')), lastCheckin: $at($row->last_checkin_at ?? $row->activated_at),
            revoked: $row->revoked_at !== null || $row->checkin_status === 'revoked', revokedMessage: $row->checkin_message,
            warnDays: (int) config('zoe.license.warn_days', 30),
        ));
        if ($s['moved_since'] !== null && $meta('moved_detected_at') === null) {
            DB::table('system_meta')->updateOrInsert(['key' => 'moved_detected_at'], ['value' => $s['moved_since']->format(DATE_ATOM), 'updated_at' => now()]);
        }
        unset($s['moved_since']);
        // A release whose guarded files were changed is view-only, whatever the key says (the check-in reports it).
        $release = ReleaseManifest::check();
        if (! $release['ok']) {
            $s = ['state' => 'read_only', 'read_only' => true, 'message' => 'This copy of '.config('zoe.name').' has been changed ('.$release['problems'][0]
                .'). It is view only until it is put back. Contact '.$contact.'.'] + $s;
        }

        return $s;
    }
}
