<?php

namespace App\Providers;

use App\Domain\Licensing\Licence;
use Illuminate\Support\ServiceProvider;
use ZionEX\Platform\Audit\Recorder;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Licence::class);
    }

    public function boot(): void
    {
        // Every change goes through the recorder; while the licence is read-only (or missing) nothing changes.
        $this->app->make(Recorder::class)->guardWith(fn () => $this->app->make(Licence::class)->assertWritable());
    }
}
