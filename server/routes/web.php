<?php

use App\Http\Controllers\Api;
use App\Http\Controllers\PasskeyController;
use App\Http\Controllers\PasskeySignInController;
use App\Http\Controllers\SignInController;
use App\Http\Controllers\TwoStepSetupController;
use App\Http\Middleware\EnsureTwoStep;
use App\Http\Middleware\SignOutWhenIdle;
use Illuminate\Support\Facades\Route;
use Spatie\LaravelPasskeys\Http\Controllers\GeneratePasskeyAuthenticationOptionsController;

// The back office (web/, built into public/app-build, a folder apart from the /app/ paths so no web server mistakes a
// page path for it): every /app/ path answers with its index.html; the app routes itself.
Route::redirect('/', '/app/');
Route::get('/app/{path?}', function () {
    $index = public_path('app-build/index.html');
    abort_unless(is_file($index), 503, 'The back-office screens are not built yet: run "npm run build" in the web folder.');

    return response()->file($index, ['Cache-Control' => 'no-cache', 'Content-Type' => 'text/html; charset=UTF-8']);
})->where('path', '.*');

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

// Back-office API (JSON, same session). Everything but the public bits needs a signed-in person with their second
// step set up and their own password chosen.
Route::prefix('api')->group(function () {
    Route::get('public', [Api\ChurchController::class, 'publicInfo']);
    Route::get('church/logo', [Api\ChurchController::class, 'logoFile']);

    // Support and IT accounts are signed out after a quiet spell (SignOutWhenIdle).
    Route::middleware(['auth', SignOutWhenIdle::class])->group(function () {
        Route::put('account/password', [Api\AccountController::class, 'password'])->middleware('throttle:10,1');

        Route::middleware(EnsureTwoStep::class)->group(function () {
            Route::get('account/access', [Api\AccountController::class, 'access']);
            Route::get('notifications', [Api\AccountController::class, 'notifications']);
            Route::post('notifications/read', [Api\AccountController::class, 'readNotifications']);

            Route::get('church', [Api\ChurchController::class, 'show']);
            Route::patch('church', [Api\ChurchController::class, 'update']);
            Route::post('church/logo', [Api\ChurchController::class, 'logo']);
            Route::delete('church/logo', [Api\ChurchController::class, 'removeLogo']);
            Route::get('setup', [Api\ChurchController::class, 'setup']);
            Route::post('setup/finish', [Api\ChurchController::class, 'finishSetup']);
            Route::post('setup/test-email', [Api\ChurchController::class, 'testEmail'])->middleware('throttle:5,1');

            Route::get('licence', [Api\LicenceController::class, 'show']);
            Route::post('licence', [Api\LicenceController::class, 'activate'])->middleware('throttle:10,1');

            Route::get('units', [Api\StructureController::class, 'index']);
            Route::post('units', [Api\StructureController::class, 'store']);
            Route::patch('units/{id}', [Api\StructureController::class, 'update'])->whereUuid('id');
            Route::post('units/{id}/close', [Api\StructureController::class, 'close'])->whereUuid('id');
            Route::post('units/{id}/reopen', [Api\StructureController::class, 'reopen'])->whereUuid('id');

            Route::get('departments', [Api\DepartmentController::class, 'index']);
            Route::post('departments', [Api\DepartmentController::class, 'store']);
            Route::patch('departments/{id}', [Api\DepartmentController::class, 'update'])->whereUuid('id');
            Route::post('departments/{id}/close', [Api\DepartmentController::class, 'close'])->whereUuid('id');
            Route::get('groups', [Api\DepartmentController::class, 'groups']);
            Route::post('groups', [Api\DepartmentController::class, 'storeGroup']);
            Route::patch('groups/{id}', [Api\DepartmentController::class, 'updateGroup'])->whereUuid('id');
            Route::post('groups/{id}/close', [Api\DepartmentController::class, 'closeGroup'])->whereUuid('id');

            Route::get('staff', [Api\StaffController::class, 'index']);
            Route::post('staff', [Api\StaffController::class, 'store']);
            Route::post('staff/{id}/roles', [Api\StaffController::class, 'give'])->whereUuid('id');
            Route::delete('role-assignments/{assignment}', [Api\StaffController::class, 'takeAway'])->whereUuid('assignment');
            Route::post('staff/{id}/close', [Api\StaffController::class, 'close'])->whereUuid('id');
            Route::post('staff/{id}/reopen', [Api\StaffController::class, 'reopen'])->whereUuid('id');
            Route::put('staff/{id}/sign-in-method', [Api\StaffController::class, 'signInMethod'])->whereUuid('id');
            Route::put('staff/{id}/password', [Api\StaffController::class, 'temporaryPassword'])->whereUuid('id');
            Route::post('staff/{id}/reset-two-step', [Api\StaffController::class, 'resetTwoStep'])->whereUuid('id');

            Route::get('roles', [Api\RoleController::class, 'index']);
            Route::post('roles', [Api\RoleController::class, 'store']);
            Route::patch('roles/{id}', [Api\RoleController::class, 'update'])->whereUuid('id');
            Route::post('roles/{id}/close', [Api\RoleController::class, 'close'])->whereUuid('id');

            // Members and visitors (part 2a).
            Route::get('members', [Api\MemberController::class, 'index']);
            Route::get('members/choices', [Api\MemberController::class, 'choices']);
            Route::get('members/similar', [Api\MemberController::class, 'similar']);
            Route::post('members', [Api\MemberController::class, 'store']);
            Route::get('members/{id}', [Api\MemberController::class, 'show'])->whereUuid('id');
            Route::patch('members/{id}', [Api\MemberController::class, 'update'])->whereUuid('id');
            Route::post('members/{id}/stage', [Api\MemberController::class, 'stage'])->whereUuid('id');
            Route::post('members/{id}/status', [Api\MemberController::class, 'status'])->whereUuid('id');
            Route::post('members/{id}/transfer', [Api\MemberController::class, 'transfer'])->whereUuid('id');
            Route::post('members/{id}/consents', [Api\MemberController::class, 'consent'])->whereUuid('id');
            Route::post('members/{id}/erase', [Api\MemberController::class, 'erase'])->whereUuid('id')->middleware('throttle:10,1');
            Route::get('members/{id}/data', [Api\MemberController::class, 'data'])->whereUuid('id')->middleware('throttle:20,1');
            Route::get('members/{id}/assignees', [Api\FollowUpController::class, 'assignees'])->whereUuid('id');
            Route::post('members/{id}/follow-ups', [Api\FollowUpController::class, 'store'])->whereUuid('id');
            Route::get('households', [Api\MemberController::class, 'households']);
            Route::patch('households/{id}', [Api\MemberController::class, 'updateHousehold'])->whereUuid('id');
            Route::get('follow-ups', [Api\FollowUpController::class, 'index']);
            Route::get('follow-ups/assignees', [Api\FollowUpController::class, 'assigneesAt']);
            Route::put('follow-ups/{id}/assignee', [Api\FollowUpController::class, 'reassign'])->whereUuid('id');
            Route::post('follow-ups/{id}/done', [Api\FollowUpController::class, 'done'])->whereUuid('id');
            Route::post('follow-ups/{id}/cancel', [Api\FollowUpController::class, 'cancel'])->whereUuid('id');
            Route::get('journey-stages', [Api\JourneyStageController::class, 'index']);
            Route::post('journey-stages', [Api\JourneyStageController::class, 'store']);
            Route::put('journey-stages/order', [Api\JourneyStageController::class, 'order']);
            Route::patch('journey-stages/{id}', [Api\JourneyStageController::class, 'update'])->whereUuid('id');
            Route::post('journey-stages/{id}/close', [Api\JourneyStageController::class, 'close'])->whereUuid('id');
            Route::post('journey-stages/{id}/reopen', [Api\JourneyStageController::class, 'reopen'])->whereUuid('id');

            Route::get('audit', [Api\AuditController::class, 'index']);
            Route::get('audit/verify', [Api\AuditController::class, 'verify']);

            // The ZionEX office frame: menu, own settings, Church Portal, search, Report a problem, Export.
            Route::get('shell', [Api\OfficeController::class, 'shell']);
            Route::put('prefs', [Api\OfficeController::class, 'prefs']);
            Route::post('favourites', [Api\OfficeController::class, 'favourite']);
            Route::get('portal', [Api\OfficeController::class, 'portal']);
            Route::get('search', [Api\OfficeController::class, 'search'])->middleware('throttle:60,1');
            Route::post('problem-reports', [Api\OfficeController::class, 'reportProblem'])->middleware('throttle:5,1');
            Route::get('export/{list}', Api\ExportController::class)->whereAlpha('list')->middleware('throttle:20,1');
        });
    });
});
