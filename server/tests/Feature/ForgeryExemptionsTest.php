<?php

use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;

// Calls from other servers (payment providers, mail apps' one-click unsubscribe, the church's own media server) carry
// no form token and no browser origin, so their routes must be exempt from the forgery check. Laravel turns that
// check off in tests, which hid that the routes exempted a subclass (ValidateCsrfToken) instead of the class the web
// group runs (PreventRequestForgery): every such call was refused with 419. Here the check runs as in production.

beforeEach(function () {
    $this->app->instance(PreventRequestForgery::class, new class($this->app, $this->app->make(Encrypter::class)) extends PreventRequestForgery
    {
        protected function runningUnitTests()
        {
            return false;
        }
    });
});

it('lets other servers call the routes made for them, as in production', function () {
    churchWithAssemblies(['features' => ['media']]);
    expect($this->postJson('/payments/notice/custom', [])->status())->not->toBe(419);
    $this->postJson('/media/own/auth', ['action' => 'read', 'path' => 'live/abcdefghij'])->assertUnauthorized(); // answered, not refused as forged
    expect($this->post('/m/stop/'.str_repeat('0', 8).'-0000-7000-8000-000000000000')->status())->not->toBe(419);
});

it('still refuses a forged form post to any other route', function () {
    $this->post('/auth/sign-in', ['email' => 'a@b.test', 'password' => 'x'])->assertStatus(419);
});

it('exempts only the class the web group runs', function () {
    $web = app(Kernel::class)->getMiddlewareGroups()['web'];
    expect($web)->toContain(PreventRequestForgery::class);
    expect(file_get_contents(base_path('routes/web.php')))->not->toContain('ValidateCsrfToken')->not->toContain('VerifyCsrfToken');
});
