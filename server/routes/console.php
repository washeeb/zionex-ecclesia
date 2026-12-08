<?php

use App\Domain\Church\ChurchStructure;
use App\Domain\Licensing\Licence;
use App\Models\Church;
use Illuminate\Support\Facades\Artisan;
use ZionEX\Platform\Audit\Actor;
use ZionEX\Platform\Licensing\LicenseException;

Artisan::command('ecclesia:install {name : the church or denomination\'s name} {--currency=GHS} {--timezone=Africa/Accra}', function (ChurchStructure $structure) {
    $church = $structure->install($this->argument('name'), $this->option('currency'), $this->option('timezone'));
    $this->info("{$church->name} is set up, with its head office.");
    $this->line('Next: send this installation code to '.config('ecclesia.vendor').' for a licence key, then run licence:activate.');
    $this->line(Licence::installationCode());
})->purpose('First run: set up the church and its head office');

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
