<?php

namespace App\Providers;

use App\Domain\Licensing\Licence;
use App\Security\MailCodeSender;
use Illuminate\Support\ServiceProvider;
use ZionEX\Platform\Audit\Recorder;
use ZionEX\Platform\Identity\CodeSender;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Licence::class);
        $this->app->bind(CodeSender::class, MailCodeSender::class);
    }

    public function boot(): void
    {
        // Every change goes through the recorder; while the licence is read-only (or missing) nothing changes.
        $this->app->make(Recorder::class)->guardWith(fn () => $this->app->make(Licence::class)->assertWritable());
    }
}
