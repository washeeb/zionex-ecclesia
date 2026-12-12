<?php

use App\Domain\Backup\BackupException;
use App\Domain\Backup\Backups;
use App\Domain\Church\ChurchStructure;
use App\Domain\Giving\Receipts;
use App\Domain\Licensing\CheckIn;
use App\Domain\Licensing\Licence;
use App\Domain\Licensing\Watermark;
use App\Domain\Messages\Messaging;
use App\Domain\Messages\Reminders;
use App\Domain\Payments\OnlinePayments;
use App\Domain\Staff\StaffException;
use App\Domain\Staff\StaffService;
use App\Models\Church;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;
use ZionEX\Platform\Audit\Actor;
use ZionEX\Platform\Licensing\LicenseException;

Artisan::command('zoe:install {name : the church or denomination\'s name} {--currency=GHS} {--timezone=Africa/Accra}', function (ChurchStructure $structure) {
    $church = $structure->install($this->argument('name'), $this->option('currency'), $this->option('timezone'));
    $this->info("{$church->name} is set up, with its head office.");
    $this->line('Next: send this installation code to '.config('zoe.vendor').' for a licence key, then run licence:activate.');
    $this->line(Licence::installationCode());
})->purpose('First run: set up the church and its head office');

Artisan::command('zoe:super-admin {email} {name}', function (StaffService $staff) {
    $church = Church::query()->first();
    if (! $church) {
        $this->error('Run zoe:install first.');

        return 1;
    }
    // Asked for, never passed on the command line (it would stay in the shell history).
    $password = (string) $this->secret('Choose a password (at least 12 characters, letters with numbers or symbols)');
    if ($password !== (string) $this->secret('Type it again')) {
        $this->error('The two passwords are not the same. Nothing was changed.');

        return 1;
    }
    try {
        $owner = $staff->firstSuperAdmin($church, $this->argument('name'), $this->argument('email'), $password);
    } catch (StaffException $e) {
        $this->error($e->getMessage());

        return 1;
    }
    $this->info("{$owner->name} is the super admin. They set up a second step (authenticator app or passkey) at their first sign-in.");
})->purpose('First run: the church\'s first super admin, who then adds the other staff');

Artisan::command('zoe:support {email} {name}', function (StaffService $staff) {
    $church = Church::query()->first();
    if (! $church) {
        $this->error('Run zoe:install first.');

        return 1;
    }
    $password = (string) $this->secret('Password for the support account (at least 12 characters)');
    if ($password !== (string) $this->secret('Type it again')) {
        $this->error('The two passwords are not the same. Nothing was changed.');

        return 1;
    }
    try {
        $staff->supportAccount($church, $this->argument('name'), $this->argument('email'), $password);
    } catch (StaffException $e) {
        $this->error($e->getMessage());

        return 1;
    }
    $this->info('The SyncLytics support account is ready. Every action it takes is recorded; the church can switch it off.');
})->purpose('Add or update the SyncLytics support account');

Artisan::command('licence:status', function (Licence $licence) {
    $s = $licence->status();
    $this->line('State: '.$s['state'].($s['message'] ? " — {$s['message']}" : ''));
    if ($s['license_id']) {
        $this->line("Licence {$s['short']} for {$s['customer']}, until ".substr((string) $s['expires_at'], 0, 10));
    }
    $this->line('Installation code: '.Licence::installationCode());
})->purpose('Show the licence state and this installation\'s code');

Artisan::command('licence:activate {key}', function (Licence $licence) {
    $church = Church::query()->firstOrFail();
    try {
        $p = $licence->activate(Actor::system($church->id, 'Licence activation', 'cli'), $this->argument('key'));
    } catch (LicenseException $e) {
        $this->error($e->getMessage());

        return 1;
    }
    $this->info("Licence for {$p['customer']} activated, until {$p['expires_at']}.");
})->purpose('Enter the licence key from SyncLytics');

// The daily check-in with SyncLytics' licence server (part 12a): the licence still stands, a renewed key, the newest version.
Artisan::command('licence:checkin', function (CheckIn $checkIn) {
    $r = $checkIn->run();
    $r['ok'] ? $this->info($r['message']) : $this->warn($r['message']);
})->purpose('Check in with SyncLytics\' licence server');
Schedule::command('licence:checkin')->dailyAt('03:15')->withoutOverlapping(30);

// Who a leaked copy was given to: the hidden stamp in any PHP file of a release.
Artisan::command('zoe:trace {file : a PHP file from the copy}', function () {
    $found = Watermark::reveal((string) @file_get_contents($this->argument('file')));
    if (! $found) {
        $this->warn('No hidden stamp found.');

        return 1;
    }
    foreach (array_unique($found) as $ref) {
        $this->info("Build and church: {$ref}");
    }
})->purpose('Read the hidden build stamp in a file from a release');

// Messages (parts 6a, 6b): write the day's automatic reminders, send the messages that are due, and ask the SMS provider what became of those sent. The server's
// scheduler runs it every minute (cron: * * * * * php artisan schedule:run).
Artisan::command('zoe:messages', function (Messaging $messaging, Reminders $reminders) {
    $written = $reminders->run();
    $sent = $messaging->sendDue();
    $settled = $messaging->checkDeliveries();
    if ($written || $sent || $settled) {
        $this->line("Reminders written: {$written}; messages sent: {$sent}; delivery reports: {$settled}.");
    }
})->purpose('Send messages that are due and collect delivery reports');

Schedule::command('zoe:messages')->everyMinute()->withoutOverlapping(10);

// Paying online (part 7c): ask the provider about payments still waiting (a notice can go astray), and give up on
// those with no word for two days.
Artisan::command('zoe:payments', function (OnlinePayments $payments) {
    $n = $payments->settleWaiting();
    if ($n) {
        $this->line("Online payments settled: {$n}.");
    }
})->purpose('Check online payments still waiting with the provider');

Schedule::command('zoe:payments')->everyFiveMinutes()->withoutOverlapping(10);

// Receipts and giving statements by SMS or e-mail (part 7d).
Artisan::command('zoe:receipts', function (Receipts $receipts) {
    $n = $receipts->sendDue();
    if ($n) {
        $this->line("Receipts and statements sent: {$n}.");
    }
})->purpose('Send receipts and giving statements waiting to go');

Schedule::command('zoe:receipts')->everyMinute()->withoutOverlapping(10);

// Backups (part 12b, free): every night, the newest few kept on the server, the newest checked each week by restoring
// it into a scratch database. The installers make one before every update.
Artisan::command('zoe:backup {--by=Backup from the command line : who or what asked, for the list} {--check : check the newest backup instead of making one} {--no-drill : with --check, only see that it reads back}', function (Backups $backups) {
    try {
        if ($this->option('check')) {
            $run = $backups->checkLatest(! $this->option('no-drill'));
            $run->verify_ok ? $this->info("{$run->file_name}: {$run->verify_result}") : $this->warn("{$run->file_name}: {$run->verify_result}");

            return $run->verify_ok ? 0 : 1;
        }
        // The installers say who asked ("Before the update"); the scheduler runs it as the nightly backup.
        $run = $backups->run((string) $this->option('by'));
        $this->info("Backup made: {$run->file_name} (".number_format($run->size_bytes / 1048576, 1).' MB) in '.$backups->localDir());
    } catch (BackupException $e) {
        $this->error($e->getMessage());

        return 1;
    }
})->purpose('Make a backup now (or check the newest with --check)');

Schedule::command('zoe:backup', ['--by' => 'Nightly backup'])->dailyAt((string) config('backup.time'))->withoutOverlapping(120);
Schedule::command('zoe:backup --check')->weeklyOn(0, '04:30')->withoutOverlapping(60);

Artisan::command('zoe:restore {file : the .synbak file} {--force : do not ask}', function (Backups $backups) {
    $file = (string) $this->argument('file');
    if (! $this->option('force') && ! $this->confirm("This replaces the whole database and the files with the backup {$file}. Everything entered since it was made is lost. Go on?")) {
        return 1;
    }
    try {
        $m = $backups->restore($file);
        $this->info('Restored the backup made '.($m['created_at'] ?? 'at an unknown time').'. Its .env is in .env.from-backup: if APP_KEY or ZIONEX_AUDIT_KEY differ, copy them across.');
    } catch (BackupException $e) {
        $this->error($e->getMessage());

        return 1;
    }
})->purpose('Put a backup back (replaces the database and the files)');

// Keys made once by the installers and never changed: a new one would make backups unreadable or the audit trail fail its check.
$writeEnv = function (string $key, string $value): void {
    $env = app()->environmentFilePath();
    $content = is_file($env) ? (string) file_get_contents($env) : '';
    $content = preg_match("/^{$key}=.*$/m", $content) ? (string) preg_replace("/^{$key}=.*$/m", "{$key}={$value}", $content) : rtrim($content)."\n{$key}={$value}\n";
    file_put_contents($env, $content);
};

Artisan::command('zoe:backup:key', function () use ($writeEnv) {
    $content = is_file(app()->environmentFilePath()) ? (string) file_get_contents(app()->environmentFilePath()) : '';
    if (preg_match('/^BACKUP_PASSPHRASE=(.{12,})$/m', $content)) {
        $this->info('A backup passphrase is already set. It is not shown again; keep your written copy safe.');

        return 0;
    }
    $words = implode('-', array_map(fn () => Str::lower(Str::random(5)), range(1, 6)));
    $writeEnv('BACKUP_PASSPHRASE', $words);
    $this->warn('Backup passphrase (write it down and keep it away from the server: without it no backup can be restored):');
    $this->line("  {$words}");
    $this->callSilent('config:clear');
})->purpose('Make the backup passphrase (BACKUP_PASSPHRASE in .env) if there is none');

Artisan::command('zoe:audit-key', function () use ($writeEnv) {
    $content = is_file(app()->environmentFilePath()) ? (string) file_get_contents(app()->environmentFilePath()) : '';
    if (preg_match('/^ZIONEX_AUDIT_KEY=.{32,}$/m', $content)) {
        $this->info('The audit trail key is already set (it is never changed: the trail is checked with it).');

        return 0;
    }
    $writeEnv('ZIONEX_AUDIT_KEY', bin2hex(random_bytes(32)));
    $this->info('Audit trail key made (ZIONEX_AUDIT_KEY in .env). It is in every backup with the rest of .env.');
    $this->callSilent('config:clear');
})->purpose('Make the audit trail key (ZIONEX_AUDIT_KEY in .env) if there is none');
