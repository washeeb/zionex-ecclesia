<?php

namespace App\Console\Commands;

use App\Domain\Licensing\ReleaseManifest;
use App\Domain\Licensing\Watermark;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use PharData;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ZionEX\Platform\Licensing\Signer;
use ZipArchive;

/**
 * SyncLytics only: build the copy of Zoe delivered to one church (part 12a, as the Suite's release build).
 *
 *  1. the committed server code (git HEAD: nothing uncommitted, no .env, no secrets, no tests);
 *  2. a hidden stamp in every PHP file of app/, so a leaked copy names the church it was given to (`zoe:trace`);
 *  3. a release manifest: the version, and the hashes of the files that enforce the licence, signed with SyncLytics'
 *     key. The installation goes view-only if they are changed, and trusts only production keys;
 *  4. the screens (office and member app), built into public/app-build;
 *  5. the PHP libraries (vendor/, exactly composer.lock, no development tools), so installing or updating needs no
 *     download and no access to SyncLytics' private repositories.
 */
final class ReleaseBuildCommand extends Command
{
    protected $signature = 'release:build {--customer= : the church this copy is for} {--release= : the version, such as 1.0.0}
        {--license= : their licence id, if known} {--key= : path to the signing key file} {--out= : output folder (default ../dist)}
        {--without-web : skip building the screens (tests only)} {--without-libraries : leave out vendor/ (tests only)}
        {--composer=composer : how to run Composer here (a composer.phar path is run with this PHP)}';

    protected $description = 'SyncLytics only: build a stamped, signed release of Zoe for one church';

    public function handle(): int
    {
        $customer = trim((string) $this->option('customer'));
        $version = trim((string) $this->option('release'));
        if ($customer === '' || ! preg_match('/^\d+\.\d+\.\d+$/', $version)) {
            $this->error('Give --customer and --release (a version such as 1.0.0).');

            return self::FAILURE;
        }
        $keys = $this->keys((string) $this->option('key'));
        if (is_string($keys)) {
            $this->error($keys);

            return self::FAILURE;
        }
        $build = 'B'.strtoupper(Str::random(8));
        $repo = dirname(base_path());
        $out = rtrim((string) ($this->option('out') ?: $repo.DIRECTORY_SEPARATOR.'dist'), '/\\');
        $dir = $out.DIRECTORY_SEPARATOR.$build;
        File::ensureDirectoryExists($dir);

        // 1. Committed code only.
        $tar = $dir.DIRECTORY_SEPARATOR.'server.tar';
        $r = Process::path($repo)->run(['git', 'archive', '--format=tar', '-o', $tar, 'HEAD:server']);
        if (! $r->successful()) {
            $this->error('git archive failed: '.$r->errorOutput());

            return self::FAILURE;
        }
        $root = $dir.DIRECTORY_SEPARATOR.'server';
        (new PharData($tar))->extractTo($root);
        unset($r);
        @unlink($tar);
        File::deleteDirectory($root.'/tests');
        File::delete([$root.'/phpunit.xml']);
        // The installers (Ubuntu script, Docker) travel with the release: they are run from the unpacked ZIP.
        $itar = $dir.DIRECTORY_SEPARATOR.'installer.tar';
        if (Process::path($repo)->run(['git', 'archive', '--format=tar', '-o', $itar, 'HEAD:installer'])->successful()) {
            (new PharData($itar))->extractTo($dir.DIRECTORY_SEPARATOR.'installer');
            @unlink($itar);
        }
        $commit = trim(Process::path($repo)->run(['git', 'rev-parse', 'HEAD'])->output());
        if (trim(Process::path($repo)->run(['git', 'status', '--porcelain', '--', 'server', 'web'])->output()) !== '') {
            $this->warn('There are uncommitted changes: the server code comes from the last commit, the screens from the working folder.');
        }

        // 2. Hidden stamp.
        $stamp = "\n// ".Watermark::hide("{$build}|{$customer}")."\n";
        $n = 0;
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.DIRECTORY_SEPARATOR.'app', RecursiveDirectoryIterator::SKIP_DOTS)) as $f) {
            if ($f->isFile() && str_ends_with($f->getFilename(), '.php')) {
                file_put_contents($f->getPathname(), rtrim((string) file_get_contents($f->getPathname()))."\n".$stamp, LOCK_EX);
                $n++;
            }
        }

        // 3. Signed manifest.
        $manifest = ['build_id' => $build, 'version' => $version, 'product' => config('zoe.product'), 'customer' => $customer,
            'license_id' => $this->option('license') ?: null, 'commit' => $commit, 'created_at' => now()->toIso8601String(), 'kid' => $keys['kid'],
            'files' => ReleaseManifest::hashes($root)];
        $manifest['sig'] = Signer::sign($manifest, $keys['secret']);
        file_put_contents($root.DIRECTORY_SEPARATOR.ReleaseManifest::PATH, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        // 4. The screens.
        if (! $this->option('without-web')) {
            $b = Process::path($repo.DIRECTORY_SEPARATOR.'web')->env(['VITE_BUILD_STAMP' => $build])->timeout(900)->run(['npm', 'run', 'build']);
            if (! $b->successful() || ! is_file(public_path('app-build/index.html')) || ! is_file(public_path('app-build/my.html'))) {
                $this->error('Building the screens failed (run npm ci in web/ first): '.$b->errorOutput());

                return self::FAILURE;
            }
            File::copyDirectory(public_path('app-build'), $root.DIRECTORY_SEPARATOR.'public'.DIRECTORY_SEPARATOR.'app-build');
        }

        // 5. The PHP libraries.
        if (! $this->option('without-libraries')) {
            $composer = (string) $this->option('composer');
            $cmd = str_ends_with(strtolower($composer), '.phar') ? [PHP_BINARY, $composer] : [$composer];
            $b = Process::path($root)->timeout(1800)->run([...$cmd, 'install', '--no-dev', '--optimize-autoloader', '--no-interaction', '--no-progress']);
            if (! $b->successful() || ! is_file($root.'/vendor/autoload.php')) {
                $this->error('Adding the PHP libraries failed (or give --composer=<path to composer.phar>): '.$b->errorOutput());

                return self::FAILURE;
            }
            foreach (glob($root.'/bootstrap/cache/*.php') ?: [] as $cached) {
                @unlink($cached); // made on this PC: the server makes its own
            }
        }

        $zip = $out.DIRECTORY_SEPARATOR.'zionex-zoe-'.$version.'-'.Str::slug($customer).'-'.$build.'.zip';
        $z = new ZipArchive;
        $z->open($zip, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS)) as $f) {
            if ($f->isFile()) {
                $z->addFile($f->getPathname(), str_replace('\\', '/', substr($f->getPathname(), strlen($dir) + 1)));
            }
        }
        $z->close();
        // Which build went to whom, kept beside the builds (no database needed on SyncLytics' PC).
        file_put_contents($out.DIRECTORY_SEPARATOR.'builds.jsonl', json_encode(['build_id' => $build, 'version' => $version, 'customer' => $customer,
            'license_id' => $this->option('license') ?: null, 'commit' => $commit, 'built_by' => get_current_user(), 'created_at' => now()->toIso8601String()])."\n", FILE_APPEND | LOCK_EX);
        $this->info("Zoe {$version}, build {$build} for {$customer}: {$zip} ({$n} files stamped, ".count($manifest['files']).' files guarded).');

        return self::SUCCESS;
    }

    /** The signing key, which must be a production key Zoe trusts. @return array{kid: string, secret: string}|string */
    private function keys(string $path): array|string
    {
        if ($path === '' || ! is_readable($path)) {
            return 'Give --key: the path to SyncLytics\' signing key file.';
        }
        $data = json_decode((string) file_get_contents($path), true);
        $secret = base64_decode((string) ($data['secret'] ?? ''), true);
        $kid = (string) ($data['kid'] ?? '');
        if (! $secret || strlen($secret) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            return 'The signing key file is damaged.';
        }
        $trusted = (array) config('zoe.license.public_keys');
        if ($kid === 'dev' || ! isset($trusted[$kid])) {
            return "Key {$kid} is not a production key listed in config/zoe.php; installations would not trust this build.";
        }
        if (! hash_equals(Signer::unb64((string) $trusted[$kid]) ?: '', sodium_crypto_sign_publickey_from_secretkey($secret))) {
            return "The key file does not match the public key listed for {$kid} in config/zoe.php.";
        }

        return ['kid' => $kid, 'secret' => $secret];
    }
}
