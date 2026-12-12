<?php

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
