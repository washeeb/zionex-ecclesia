<?php

use App\Http\Controllers\PasskeyController;
use App\Http\Controllers\PasskeySignInController;
use App\Http\Controllers\SignInController;
use App\Http\Controllers\TwoStepSetupController;
use App\Http\Middleware\EnsureTwoStep;
use Illuminate\Support\Facades\Route;
use Spatie\LaravelPasskeys\Http\Controllers\GeneratePasskeyAuthenticationOptionsController;

Route::get('/', fn () => view('welcome'));

// Staff sign-in (JSON, session cookie). The back office (part 1c) calls these.
Route::prefix('auth')->group(function () {
    // Not signed in yet. Throttled; the password step also counts tries per e-mail address.
    Route::post('sign-in', [SignInController::class, 'password'])->name('auth.sign_in');
    Route::post('two-step', [SignInController::class, 'twoStep'])->middleware('throttle:10,1');
    Route::post('two-step/resend', [SignInController::class, 'resend'])->middleware('throttle:5,1');
    Route::get('passkey/options', GeneratePasskeyAuthenticationOptionsController::class)->middleware('throttle:20,1');
    Route::post('passkey', PasskeySignInController::class)->middleware('throttle:10,1');

    Route::middleware('auth')->group(function () {
        Route::post('sign-out', [SignInController::class, 'signOut']);
        Route::get('me', [SignInController::class, 'me']);
        // Setting up a second step is allowed while one is still owed (EnsureTwoStep lets nothing else through).
        Route::post('two-step/app/start', [TwoStepSetupController::class, 'start']);
        Route::post('two-step/app/confirm', [TwoStepSetupController::class, 'confirm']);
        Route::get('passkeys/options', [PasskeyController::class, 'options']);
        Route::post('passkeys', [PasskeyController::class, 'store']);

        Route::middleware(EnsureTwoStep::class)->group(function () {
            Route::post('two-step/app/disable', [TwoStepSetupController::class, 'disable']);
            Route::get('passkeys', [PasskeyController::class, 'index']);
            Route::delete('passkeys/{id}', [PasskeyController::class, 'destroy'])->whereNumber('id');
        });
    });
});
