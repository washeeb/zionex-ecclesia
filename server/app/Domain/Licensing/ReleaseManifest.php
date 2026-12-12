<?php

namespace App\Domain\Licensing;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ZionEX\Platform\Licensing\Signer;

/**
 * Tamper detection for release builds (part 12a, as in the Suite). `release:build` hashes the files that enforce the
 * licence and signs the list with SyncLytics' key; at run time Zoe checks the signature and the hashes. A changed file
 * makes the installation view-only and is reported at the daily check-in. (Someone with the source can still take the
 * checks out; this raises the cost and leaves evidence.) A copy run from the repository has no manifest and is a
 * development copy.
 */
final class ReleaseManifest
{
    // Outside storage/: every installer keeps a server's storage on updates, so a manifest there would never be replaced.
    public const PATH = 'bootstrap/release-manifest.json';

    /** Files guarded in every release (relative to the server folder). */
    public const PROTECTED = [
        'app/Domain/Licensing', 'app/Security/Authorizer.php', 'app/Security/RoleCatalog.php', 'app/Providers/AppServiceProvider.php',
        'app/Http/Middleware/MemberAppOpen.php', 'bootstrap/app.php', 'config/zoe.php', 'routes',
    ];

    private static ?array $result = null;

    public static function data(): ?array
    {
        $path = base_path(self::PATH);
        $raw = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        return is_array($raw) ? $raw : null;
    }

    /** The version this copy was built as; "dev" for a copy run from the repository. */
    public static function version(): string
    {
        return (string) (self::data()['version'] ?? 'dev');
    }

    /** Every protected file with its SHA-256, in a stable order. @return array<string, string> */
    public static function hashes(string $root): array
    {
        $files = [];
        foreach (self::PROTECTED as $p) {
            $full = $root.DIRECTORY_SEPARATOR.$p;
            if (is_dir($full)) {
                foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($full, FilesystemIterator::SKIP_DOTS)) as $f) {
                    if ($f->isFile()) {
                        $files[str_replace('\\', '/', substr($f->getPathname(), strlen($root) + 1))] = hash_file('sha256', $f->getPathname());
                    }
                }
            } elseif (is_file($full)) {
                $files[$p] = hash_file('sha256', $full);
            }
        }
        ksort($files);

        return $files;
    }

    /** @return array{release: bool, ok: bool, build_id: ?string, version: string, problems: list<string>} */
    public static function check(bool $fresh = false): array
    {
        if (self::$result !== null && ! $fresh) {
            return self::$result;
        }
        $m = self::data();
        if (! $m) {
            return self::$result = ['release' => false, 'ok' => true, 'build_id' => null, 'version' => 'dev', 'problems' => []];
        }
        $problems = [];
        $body = $m;
        unset($body['sig']);
        $kid = (string) ($m['kid'] ?? '');
        $keys = Signer::keys((array) config('zoe.license.public_keys')); // production keys only: a build signed with the dev key is not a release
        if (! isset($keys[$kid]) || ! Signer::verify($body, (string) ($m['sig'] ?? ''), $keys[$kid])) {
            $problems[] = 'The release manifest is not signed by '.config('zoe.vendor').'.';
        } else {
            $now = self::hashes(base_path());
            foreach ($m['files'] ?? [] as $path => $hash) {
                if (($now[$path] ?? null) !== $hash) {
                    $problems[] = "{$path} has been changed or removed.";
                }
            }
            foreach (array_diff_key($now, $m['files'] ?? []) as $path => $_) {
                $problems[] = "{$path} was added.";
            }
        }

        return self::$result = ['release' => true, 'ok' => $problems === [], 'build_id' => $m['build_id'] ?? null, 'version' => (string) ($m['version'] ?? 'dev'),
            'problems' => $problems];
    }

    public static function forget(): void
    {
        self::$result = null;
    }
}
