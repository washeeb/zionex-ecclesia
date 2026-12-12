<?php

use App\Http\Controllers\Api;
use App\Http\Controllers\MemberApp\MemberAccountController;
use App\Http\Controllers\MemberApp\MemberAppPageController;
use App\Http\Controllers\MemberApp\MemberAuthController;
use App\Http\Controllers\MemberApp\MemberCommunityController;
use App\Http\Controllers\MemberApp\MemberGivingController;
use App\Http\Controllers\MemberApp\MemberProfileController;
use App\Http\Controllers\OwnMediaController;
use App\Http\Controllers\PasskeyController;
use App\Http\Controllers\PasskeySignInController;
use App\Http\Controllers\PayController;
use App\Http\Controllers\PodcastFeedController;
use App\Http\Controllers\SignInController;
use App\Http\Controllers\StopLinkController;
use App\Http\Controllers\TwoStepSetupController;
use App\Http\Controllers\WatchController;
use App\Http\Middleware\EnsureTwoStep;
use App\Http\Middleware\MemberAppOpen;
use App\Http\Middleware\SignOutWhenIdle;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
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

// The member app (part 11, paid extra; web/my.html, built with the back office): its own page, manifest and service
// worker under /my/, so it installs as its own app with the church's name and its notifications reach only it.
Route::get('/my/manifest.webmanifest', [MemberAppPageController::class, 'manifest']);
Route::get('/my/sw.js', [MemberAppPageController::class, 'worker']);
Route::get('/my/{path?}', [MemberAppPageController::class, 'page'])->where('path', '.*');

// The link at the foot of e-mails to members (part 6a): signed, so it needs no sign-in and no form token.
Route::get('m/stop/{recipient}', [StopLinkController::class, 'show'])->whereUuid('recipient')->middleware(['signed', 'throttle:30,1'])->name('messages.stop');
Route::post('m/stop/{recipient}', [StopLinkController::class, 'stop'])->whereUuid('recipient')->middleware(['signed', 'throttle:30,1'])
    ->withoutMiddleware(PreventRequestForgery::class);

// Paying online (part 7c): the giving page, the page a payer comes back to, event pay links (signed, so they cannot
// be made up for someone else's ticket), and the provider's notices (no form token: the provider sends them; each is
// checked with the provider before anything is recorded).
Route::get('give', [PayController::class, 'giveForm'])->middleware('throttle:60,1');
Route::post('give', [PayController::class, 'give'])->middleware('throttle:10,1');
Route::get('give/done', [PayController::class, 'done'])->middleware('throttle:30,1');
Route::get('pay/event/{registration}', [PayController::class, 'eventForm'])->whereUuid('registration')->middleware(['signed', 'throttle:30,1'])->name('pay.event');
Route::post('pay/event/{registration}', [PayController::class, 'payEvent'])->whereUuid('registration')->middleware(['signed', 'throttle:10,1']);
Route::post('payments/notice/{provider}', [PayController::class, 'notice'])->whereIn('provider', ['hubtel', 'paystack', 'flutterwave', 'custom'])
    ->middleware('throttle:120,1')->withoutMiddleware(PreventRequestForgery::class);

// The church's public watch and sermon pages (part 10a): only once the church opens them, and only while the
// licence names the media extra. Published sermons only.
Route::get('watch', [WatchController::class, 'watch'])->middleware('throttle:120,1');
Route::get('sermons', [WatchController::class, 'sermons'])->middleware('throttle:120,1');
Route::get('sermons/{sermon}', [WatchController::class, 'sermon'])->whereUuid('sermon')->middleware('throttle:120,1');
Route::get('sermons/{sermon}/video.mp4', [WatchController::class, 'video'])->whereUuid('sermon')->middleware('throttle:600,1');
// The live cast (part 10d): live audio, light enough for any phone.
Route::get('listen', [WatchController::class, 'listen'])->middleware('throttle:120,1');
// The church's own media server asks who may stream and watch (part 10d). Called for viewers' requests, all from the
// media server's own address, so no per-address limit (it would refuse viewers); stream keys are 128-bit random.
Route::post('media/own/auth', [OwnMediaController::class, 'auth'])->withoutMiddleware(PreventRequestForgery::class);

// The podcast (part 10c): its page, the RSS feed Apple Podcasts and Spotify read, the audio and the artwork.
Route::get('podcast', [PodcastFeedController::class, 'page'])->middleware('throttle:120,1');
Route::get('podcast/feed.xml', [PodcastFeedController::class, 'feed'])->middleware('throttle:240,1');
Route::get('podcast/artwork', [PodcastFeedController::class, 'artwork'])->middleware('throttle:240,1');
Route::get('podcast/audio/{episode}.{ext}', [PodcastFeedController::class, 'audio'])->whereUuid('episode')->whereIn('ext', ['mp3', 'm4a'])->middleware('throttle:600,1');

// The member app (part 11, paid extra): members sign in apart from staff (guard "member") and never reach /api.
Route::prefix('my-api')->middleware(MemberAppOpen::class)->group(function () {
    Route::get('info', [MemberAppPageController::class, 'info']);
    Route::post('auth/send', [MemberAuthController::class, 'send'])->middleware('throttle:10,1');
    Route::post('auth/code', [MemberAuthController::class, 'code'])->middleware('throttle:10,1');
    Route::post('auth/link', [MemberAuthController::class, 'link'])->middleware('throttle:10,1');
    Route::post('auth/choose', [MemberAuthController::class, 'choose'])->middleware('throttle:10,1');
    Route::post('auth/password', [MemberAuthController::class, 'password'])->middleware('throttle:20,1');
    Route::get('auth/passkey/options', [MemberAuthController::class, 'passkeyOptions'])->middleware('throttle:20,1');
    Route::post('auth/passkey', [MemberAuthController::class, 'passkey'])->middleware('throttle:10,1');

    Route::middleware('auth:member')->group(function () {
        Route::get('auth/me', [MemberAuthController::class, 'me']);
        Route::post('auth/sign-out', [MemberAuthController::class, 'signOut']);
        Route::put('account/password', [MemberAccountController::class, 'password'])->middleware('throttle:10,1');
        Route::get('account/passkeys', [MemberAccountController::class, 'passkeys']);
        Route::get('account/passkeys/options', [MemberAccountController::class, 'passkeyOptions']);
        Route::post('account/passkeys', [MemberAccountController::class, 'addPasskey']);
        Route::delete('account/passkeys/{id}', [MemberAccountController::class, 'removePasskey'])->whereNumber('id');
        Route::get('profile', [MemberProfileController::class, 'show']);
        Route::post('profile/changes', [MemberProfileController::class, 'ask'])->middleware('throttle:20,1');
        Route::delete('profile/changes/{id}', [MemberProfileController::class, 'withdraw'])->whereUuid('id');
        Route::get('giving', [MemberGivingController::class, 'giving']);
        Route::post('give', [MemberGivingController::class, 'give'])->middleware('throttle:10,1');
        Route::get('payments/{reference}', [MemberGivingController::class, 'payment'])->where('reference', '[A-Z0-9-]{8,32}')->middleware('throttle:30,1');
        Route::get('events', [MemberGivingController::class, 'events']);
        Route::post('events/{id}/register', [MemberGivingController::class, 'register'])->whereUuid('id')->middleware('throttle:10,1');
        Route::post('registrations/{id}/pay', [MemberGivingController::class, 'payTicket'])->whereUuid('id')->middleware('throttle:10,1');
        Route::get('prayers', [MemberCommunityController::class, 'prayers']);
        Route::post('prayers', [MemberCommunityController::class, 'pray'])->middleware('throttle:10,1');
        Route::post('prayers/{id}/answered', [MemberCommunityController::class, 'answered'])->whereUuid('id');
        Route::post('prayers/{id}/withdraw', [MemberCommunityController::class, 'withdraw'])->whereUuid('id');
        Route::get('groups', [MemberCommunityController::class, 'groups']);
        Route::get('live', [MemberCommunityController::class, 'live']);
        Route::get('sermons', [MemberCommunityController::class, 'sermons']);
        Route::get('sermons/{id}', [MemberCommunityController::class, 'sermon'])->whereUuid('id');
        Route::get('sermons/{id}/video.mp4', [MemberCommunityController::class, 'video'])->whereUuid('id')->middleware('throttle:600,1');
        Route::get('push/key', [MemberProfileController::class, 'pushKey']);
        Route::post('push/subscriptions', [MemberProfileController::class, 'subscribe'])->middleware('throttle:20,1');
        Route::delete('push/subscriptions', [MemberProfileController::class, 'unsubscribe']);
    });
});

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

            Route::get('backups', [Api\BackupController::class, 'index']);
            Route::post('backups', [Api\BackupController::class, 'store'])->middleware('throttle:6,1');
            Route::post('backups/check', [Api\BackupController::class, 'check'])->middleware('throttle:6,1');
            Route::get('backups/{id}/download', [Api\BackupController::class, 'download'])->whereUuid('id')->middleware('throttle:10,1');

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

            Route::get('members/{id}/photo', [Api\MemberController::class, 'photo'])->whereUuid('id');
            Route::post('members/{id}/photo', [Api\MemberController::class, 'setPhoto'])->whereUuid('id');
            Route::delete('members/{id}/photo', [Api\MemberController::class, 'removePhoto'])->whereUuid('id');
            Route::get('members/{id}/card', [Api\MemberController::class, 'card'])->whereUuid('id');
            Route::get('member-changes', [Api\MemberChangeController::class, 'index']);
            Route::post('member-changes/{id}/approve', [Api\MemberChangeController::class, 'approve'])->whereUuid('id');
            Route::post('member-changes/{id}/decline', [Api\MemberChangeController::class, 'decline'])->whereUuid('id');
            Route::get('members/{id}/collectors', [Api\ChildrenController::class, 'collectors'])->whereUuid('id');
            Route::post('members/{id}/collectors', [Api\ChildrenController::class, 'addCollector'])->whereUuid('id');
            Route::post('child-collectors/{id}/remove', [Api\ChildrenController::class, 'removeCollector'])->whereUuid('id');
            Route::get('child-collectors/{id}/photo', [Api\ChildrenController::class, 'collectorPhoto'])->whereUuid('id');

            // Services, attendance and children's check-in (part 2b).
            Route::get('service-times', [Api\ServiceController::class, 'times']);
            Route::post('service-times', [Api\ServiceController::class, 'storeTime']);
            Route::patch('service-times/{id}', [Api\ServiceController::class, 'updateTime'])->whereUuid('id');
            Route::post('service-times/{id}/close', [Api\ServiceController::class, 'closeTime'])->whereUuid('id');
            Route::post('service-times/{id}/reopen', [Api\ServiceController::class, 'reopenTime'])->whereUuid('id');
            Route::get('services', [Api\ServiceController::class, 'index']);
            Route::get('services/today', [Api\ServiceController::class, 'today']);
            Route::post('services', [Api\ServiceController::class, 'store']);
            Route::get('services/{id}', [Api\ServiceController::class, 'show'])->whereUuid('id');
            Route::put('services/{id}/headcount', [Api\ServiceController::class, 'headcount'])->whereUuid('id');
            Route::post('services/{id}/close', [Api\ServiceController::class, 'close'])->whereUuid('id');
            Route::post('services/{id}/reopen', [Api\ServiceController::class, 'reopen'])->whereUuid('id');
            Route::get('services/{id}/people', [Api\ServiceController::class, 'people'])->whereUuid('id');
            Route::post('services/{id}/check-in', [Api\ServiceController::class, 'checkIn'])->whereUuid('id')->middleware('throttle:240,1');
            Route::post('attendances/{id}/remove', [Api\ServiceController::class, 'removeAttendance'])->whereUuid('id');
            Route::get('attendance/absent', [Api\ServiceController::class, 'absent']);
            Route::get('child-rooms', [Api\ChildrenController::class, 'rooms']);
            Route::post('child-rooms', [Api\ChildrenController::class, 'storeRoom']);
            Route::patch('child-rooms/{id}', [Api\ChildrenController::class, 'updateRoom'])->whereUuid('id');
            Route::post('child-rooms/{id}/close', [Api\ChildrenController::class, 'closeRoom'])->whereUuid('id');
            Route::post('child-rooms/{id}/reopen', [Api\ChildrenController::class, 'reopenRoom'])->whereUuid('id');
            Route::get('services/{id}/families', [Api\ChildrenController::class, 'families'])->whereUuid('id');
            Route::post('services/{id}/children', [Api\ChildrenController::class, 'checkIn'])->whereUuid('id');
            Route::get('services/{id}/labels', [Api\ChildrenController::class, 'labelsFor'])->whereUuid('id');
            // Codes are short: looking them up and collecting are limited, so nobody can try them all.
            Route::get('services/{id}/pickup', [Api\ChildrenController::class, 'pickup'])->whereUuid('id')->middleware('throttle:30,1');
            Route::post('child-checkins/{id}/collect', [Api\ChildrenController::class, 'collect'])->whereUuid('id')->middleware('throttle:30,1');
            Route::get('children/still-in', [Api\ChildrenController::class, 'stillIn']);

            // Events and registration (part 5a).
            Route::get('events', [Api\EventController::class, 'index']);
            Route::get('events/options', [Api\EventController::class, 'options']);
            Route::post('events', [Api\EventController::class, 'store']);
            Route::get('events/{id}', [Api\EventController::class, 'show'])->whereUuid('id');
            Route::patch('events/{id}', [Api\EventController::class, 'update'])->whereUuid('id');
            Route::post('events/{id}/publish', [Api\EventController::class, 'publish'])->whereUuid('id');
            Route::post('events/{id}/cancel', [Api\EventController::class, 'cancel'])->whereUuid('id');
            Route::post('events/{id}/tickets', [Api\EventController::class, 'storeTicket'])->whereUuid('id');
            Route::patch('event-tickets/{id}', [Api\EventController::class, 'updateTicket'])->whereUuid('id');
            Route::get('events/{id}/registrations', [Api\EventController::class, 'registrations'])->whereUuid('id');
            Route::post('events/{id}/registrations', [Api\EventController::class, 'register'])->whereUuid('id');
            // Codes are short: looking them up is limited, so nobody can try them all.
            Route::get('events/{id}/code', [Api\EventController::class, 'byCode'])->whereUuid('id')->middleware('throttle:30,1');
            Route::post('event-registrations/{id}/pay', [Api\EventController::class, 'pay'])->whereUuid('id');
            Route::post('event-registrations/{id}/cancel', [Api\EventController::class, 'cancelRegistration'])->whereUuid('id');
            Route::post('event-registrations/{id}/refunded', [Api\EventController::class, 'refunded'])->whereUuid('id');
            Route::post('event-registrations/{id}/check-in', [Api\EventController::class, 'checkIn'])->whereUuid('id');

            // Projects and tasks (part 8a, paid extra).
            Route::get('projects', [Api\ProjectController::class, 'index']);
            // Supplies (part 9b, paid extra inventory)
            Route::get('supplies', [Api\SupplyController::class, 'index']);
            Route::get('supplies/options', [Api\SupplyController::class, 'options']);
            Route::get('supplies/moves', [Api\SupplyController::class, 'moves']);
            Route::post('supplies', [Api\SupplyController::class, 'store']);
            Route::get('supplies/{id}', [Api\SupplyController::class, 'show'])->whereUuid('id');
            Route::patch('supplies/{id}', [Api\SupplyController::class, 'update'])->whereUuid('id');
            Route::post('supplies/{id}/moves', [Api\SupplyController::class, 'move'])->whereUuid('id');
            Route::post('supplies/{id}/send', [Api\SupplyController::class, 'send'])->whereUuid('id');
            Route::post('supply-moves/{id}/reverse', [Api\SupplyController::class, 'reverse'])->whereUuid('id');

            // Sermons and the live stream (part 10a, paid extra `media`).
            Route::get('media/options', [Api\MediaController::class, 'options']);
            Route::put('media/settings', [Api\MediaController::class, 'saveSettings']);
            Route::post('sermon-series', [Api\MediaController::class, 'storeSeries']);
            Route::patch('sermon-series/{id}', [Api\MediaController::class, 'updateSeries'])->whereUuid('id');
            Route::get('sermons', [Api\MediaController::class, 'sermons']);
            Route::post('sermons', [Api\MediaController::class, 'storeSermon']);
            Route::get('sermons/{id}', [Api\MediaController::class, 'sermon'])->whereUuid('id');
            Route::patch('sermons/{id}', [Api\MediaController::class, 'updateSermon'])->whereUuid('id');
            Route::get('live', [Api\MediaController::class, 'streams']);
            Route::post('live', [Api\MediaController::class, 'storeStream']);
            Route::patch('live/{id}', [Api\MediaController::class, 'updateStream'])->whereUuid('id');
            Route::post('live/{id}/{to}', [Api\MediaController::class, 'status'])->whereUuid('id')->whereIn('to', ['live', 'ended', 'cancelled']);
            Route::post('live/{id}/keep', [Api\MediaController::class, 'keep'])->whereUuid('id');
            // Zoe setting streams up with the church's provider (part 10b).
            Route::put('media/stream-settings', [Api\MediaController::class, 'saveStreamSettings']);
            Route::post('media/stream-settings/check', [Api\MediaController::class, 'checkStream'])->middleware('throttle:10,1');
            Route::put('media/file-storage', [Api\MediaController::class, 'saveFileStorage']);
            Route::post('media/file-storage/check', [Api\MediaController::class, 'checkFileStorage'])->middleware('throttle:10,1');
            Route::post('media/file-storage/move', [Api\MediaController::class, 'moveFiles'])->middleware('throttle:5,1');
            Route::post('media/youtube/connect', [Api\MediaController::class, 'youtubeConnect']);
            Route::get('media/youtube/callback', [Api\MediaController::class, 'youtubeCallback'])->middleware('throttle:10,1');
            Route::get('live/{id}/key', [Api\MediaController::class, 'key'])->whereUuid('id');
            Route::get('sermons/{id}/video.mp4', [Api\MediaController::class, 'sermonVideo'])->whereUuid('id');
            Route::post('sermons/{id}/fetch-recording', [Api\MediaController::class, 'fetchAgain'])->whereUuid('id');
            // The podcast (part 10c).
            Route::get('podcast', [Api\PodcastController::class, 'show']);
            Route::put('podcast/settings', [Api\PodcastController::class, 'saveSettings']);
            Route::post('podcast/artwork', [Api\PodcastController::class, 'artwork']);
            Route::post('podcast/episodes', [Api\PodcastController::class, 'store']);
            Route::patch('podcast/episodes/{id}', [Api\PodcastController::class, 'update'])->whereUuid('id');
            Route::delete('podcast/episodes/{id}', [Api\PodcastController::class, 'destroy'])->whereUuid('id');
            // Property register (part 9a, paid extra inventory)
            Route::get('property', [Api\PropertyController::class, 'index']);
            Route::get('property/options', [Api\PropertyController::class, 'options']);
            Route::get('property/loans', [Api\PropertyController::class, 'loans']);
            Route::post('property', [Api\PropertyController::class, 'store']);
            Route::get('property/{id}', [Api\PropertyController::class, 'show'])->whereUuid('id');
            Route::patch('property/{id}', [Api\PropertyController::class, 'update'])->whereUuid('id');
            Route::post('property/{id}/condition', [Api\PropertyController::class, 'report'])->whereUuid('id');
            Route::post('property/{id}/lend', [Api\PropertyController::class, 'lend'])->whereUuid('id');
            Route::post('property/{id}/back', [Api\PropertyController::class, 'giveBack'])->whereUuid('id');
            Route::post('property/{id}/repair', [Api\PropertyController::class, 'repair'])->whereUuid('id');
            Route::post('property/{id}/repaired', [Api\PropertyController::class, 'repaired'])->whereUuid('id');
            Route::post('property/{id}/dispose', [Api\PropertyController::class, 'dispose'])->whereUuid('id');
            Route::post('property/{id}/move', [Api\PropertyController::class, 'move'])->whereUuid('id');
            Route::get('property/{id}/photo', [Api\PropertyController::class, 'photo'])->whereUuid('id');
            Route::post('property/{id}/photo', [Api\PropertyController::class, 'setPhoto'])->whereUuid('id');
            Route::delete('property/{id}/photo', [Api\PropertyController::class, 'removePhoto'])->whereUuid('id');
            Route::get('projects/options', [Api\ProjectController::class, 'options']);
            Route::get('projects/towards', [Api\ProjectController::class, 'towards']);
            Route::post('projects', [Api\ProjectController::class, 'store']);
            Route::get('projects/{id}', [Api\ProjectController::class, 'show'])->whereUuid('id');
            Route::patch('projects/{id}', [Api\ProjectController::class, 'update'])->whereUuid('id');
            Route::post('projects/{id}/status', [Api\ProjectController::class, 'move'])->whereUuid('id');
            Route::post('projects/{id}/cancel', [Api\ProjectController::class, 'cancel'])->whereUuid('id');
            Route::get('projects/{id}/tasks', [Api\ProjectController::class, 'tasks'])->whereUuid('id');
            Route::post('projects/{id}/tasks', [Api\ProjectController::class, 'storeTask'])->whereUuid('id');
            Route::post('projects/{id}/updates', [Api\ProjectController::class, 'post'])->whereUuid('id');
            Route::patch('project-tasks/{id}', [Api\ProjectController::class, 'updateTask'])->whereUuid('id');
            Route::post('project-tasks/{id}/status', [Api\ProjectController::class, 'moveTask'])->whereUuid('id');
            Route::get('my-tasks', [Api\ProjectController::class, 'mine']);

            // Service planning and ministry rotas (part 5b).
            Route::get('service-plans', [Api\PlanningController::class, 'plans']);
            Route::get('service-plans/options', [Api\PlanningController::class, 'planOptions']);
            Route::post('service-plans', [Api\PlanningController::class, 'storePlan']);
            Route::get('service-plans/{id}', [Api\PlanningController::class, 'showPlan'])->whereUuid('id');
            Route::patch('service-plans/{id}', [Api\PlanningController::class, 'updatePlan'])->whereUuid('id');
            Route::post('service-plans/{id}/remove', [Api\PlanningController::class, 'removePlan'])->whereUuid('id');
            Route::post('service-plans/{id}/copy', [Api\PlanningController::class, 'copyPlan'])->whereUuid('id');
            Route::get('service-plans/{id}/people', [Api\PlanningController::class, 'planPeople'])->whereUuid('id');
            Route::post('service-plans/{id}/items', [Api\PlanningController::class, 'addItem'])->whereUuid('id');
            Route::patch('plan-items/{id}', [Api\PlanningController::class, 'updateItem'])->whereUuid('id');
            Route::post('plan-items/{id}/remove', [Api\PlanningController::class, 'removeItem'])->whereUuid('id');
            Route::post('plan-items/{id}/move', [Api\PlanningController::class, 'moveItem'])->whereUuid('id');
            Route::get('songs', [Api\PlanningController::class, 'songs']);
            Route::post('songs', [Api\PlanningController::class, 'saveSong']);
            Route::get('songs/{id}', [Api\PlanningController::class, 'song'])->whereUuid('id');
            Route::patch('songs/{id}', [Api\PlanningController::class, 'saveSong'])->whereUuid('id');
            Route::get('rotas', [Api\PlanningController::class, 'rotas']);
            Route::get('rotas/options', [Api\PlanningController::class, 'rotaOptions']);
            Route::post('rotas', [Api\PlanningController::class, 'storeRota']);
            Route::get('rotas/{id}', [Api\PlanningController::class, 'showRota'])->whereUuid('id');
            Route::patch('rotas/{id}', [Api\PlanningController::class, 'updateRota'])->whereUuid('id');
            Route::get('rotas/{id}/people', [Api\PlanningController::class, 'rotaPeople'])->whereUuid('id');
            Route::post('rotas/{id}/team', [Api\PlanningController::class, 'addTeam'])->whereUuid('id');
            Route::post('rotas/{id}/team/{member}/remove', [Api\PlanningController::class, 'removeTeam'])->whereUuid(['id', 'member']);
            Route::post('rotas/{id}/slots', [Api\PlanningController::class, 'assign'])->whereUuid('id');
            Route::post('rotas/{id}/fill', [Api\PlanningController::class, 'fill'])->whereUuid('id');
            Route::put('rota-slots/{id}/status', [Api\PlanningController::class, 'slotStatus'])->whereUuid('id');
            Route::post('rota-slots/{id}/remove', [Api\PlanningController::class, 'removeSlot'])->whereUuid('id');

            // Messages to members (part 6a).
            Route::get('messages', [Api\MessageController::class, 'index']);
            Route::get('messages/options', [Api\MessageController::class, 'options']);
            Route::get('messages/people', [Api\MessageController::class, 'people']);
            Route::post('messages/preview', [Api\MessageController::class, 'preview']);
            Route::post('messages', [Api\MessageController::class, 'store'])->middleware('throttle:30,1');
            Route::get('messages/{id}', [Api\MessageController::class, 'show'])->whereUuid('id');
            Route::get('messages/{id}/recipients', [Api\MessageController::class, 'recipients'])->whereUuid('id');
            Route::post('messages/{id}/cancel', [Api\MessageController::class, 'cancel'])->whereUuid('id');
            Route::post('messages/{id}/retry', [Api\MessageController::class, 'retry'])->whereUuid('id');
            Route::get('message-settings', [Api\MessageController::class, 'settings']);
            Route::put('message-settings', [Api\MessageController::class, 'saveSettings']);
            Route::post('message-settings/test', [Api\MessageController::class, 'testSms'])->middleware('throttle:5,1');
            Route::get('message-settings/balance', [Api\MessageController::class, 'balance'])->middleware('throttle:10,1');
            Route::get('message-templates', [Api\MessageController::class, 'templates']);
            Route::post('message-templates', [Api\MessageController::class, 'saveTemplate']);
            Route::patch('message-templates/{id}', [Api\MessageController::class, 'saveTemplate'])->whereUuid('id');
            Route::get('message-stops', [Api\MessageController::class, 'stopped']);
            Route::post('message-stops', [Api\MessageController::class, 'stop']);
            Route::post('message-stops/{id}/remove', [Api\MessageController::class, 'unstop'])->whereUuid('id');

            // Giving (part 7a, a paid extra: every permission here is off unless the licence names "giving").
            Route::get('giving/options', [Api\GivingController::class, 'options']);
            Route::get('giving/people', [Api\GivingController::class, 'people']);
            Route::get('giving', [Api\GivingController::class, 'index']);
            Route::post('giving', [Api\GivingController::class, 'store']);
            Route::get('giving/totals', [Api\GivingController::class, 'totals']);
            Route::get('giving/{id}', [Api\GivingController::class, 'show'])->whereUuid('id');
            Route::post('giving/{id}/reverse', [Api\GivingController::class, 'reverse'])->whereUuid('id');
            Route::get('offering-counts', [Api\GivingController::class, 'counts']);
            Route::post('offering-counts', [Api\GivingController::class, 'saveCount']);
            Route::get('offering-counts/{id}', [Api\GivingController::class, 'count'])->whereUuid('id');
            Route::patch('offering-counts/{id}', [Api\GivingController::class, 'saveCount'])->whereUuid('id');
            Route::post('offering-counts/{id}/confirm', [Api\GivingController::class, 'confirmCount'])->whereUuid('id');
            Route::post('offering-counts/{id}/cancel', [Api\GivingController::class, 'cancelCount'])->whereUuid('id');
            Route::get('pledges', [Api\GivingController::class, 'pledges']);
            Route::post('pledges', [Api\GivingController::class, 'pledge']);
            Route::post('pledges/{id}/cancel', [Api\GivingController::class, 'cancelPledge'])->whereUuid('id');
            Route::post('giving-funds', [Api\GivingController::class, 'saveFund']);
            Route::post('giving-funds/usual', [Api\GivingController::class, 'usualFunds']);
            Route::patch('giving-funds/{id}', [Api\GivingController::class, 'saveFund'])->whereUuid('id');
            Route::get('members/{member}/statement', [Api\GivingController::class, 'statement'])->whereUuid('member');

            // Church accounts (part 7b, in the giving paid extra).
            Route::get('finance/options', [Api\FinanceController::class, 'options']);
            Route::get('finance/entries', [Api\FinanceController::class, 'index']);
            Route::post('finance/entries', [Api\FinanceController::class, 'store']);
            Route::post('finance/transfers', [Api\FinanceController::class, 'transfer']);
            Route::post('finance/entries/{id}/approve', [Api\FinanceController::class, 'approve'])->whereUuid('id');
            Route::post('finance/entries/{id}/reject', [Api\FinanceController::class, 'reject'])->whereUuid('id');
            Route::post('finance/entries/{id}/reverse', [Api\FinanceController::class, 'reverse'])->whereUuid('id');
            Route::post('finance/accounts', [Api\FinanceController::class, 'saveAccount']);
            Route::patch('finance/accounts/{id}', [Api\FinanceController::class, 'saveAccount'])->whereUuid('id');
            Route::put('finance/settings', [Api\FinanceController::class, 'saveSettings']);
            Route::post('finance/categories', [Api\FinanceController::class, 'saveCategory']);
            Route::post('finance/categories/usual', [Api\FinanceController::class, 'usualCategories']);
            Route::patch('finance/categories/{id}', [Api\FinanceController::class, 'saveCategory'])->whereUuid('id');
            Route::get('finance/budget', [Api\FinanceController::class, 'budget']);
            Route::put('finance/budget', [Api\FinanceController::class, 'saveBudget']);
            Route::get('finance/statement', [Api\FinanceController::class, 'statement']);
            Route::get('remittances', [Api\FinanceController::class, 'remittances']);
            Route::get('remittances/due', [Api\FinanceController::class, 'remitDue']);
            Route::post('remittances', [Api\FinanceController::class, 'sendRemittance']);
            Route::post('remittances/{id}/receive', [Api\FinanceController::class, 'receiveRemittance'])->whereUuid('id');
            Route::post('remittances/{id}/withdraw', [Api\FinanceController::class, 'withdrawRemittance'])->whereUuid('id');

            // Paying online (part 7c).
            Route::get('payment-settings', [Api\PaymentController::class, 'settings']);
            Route::put('payment-settings', [Api\PaymentController::class, 'saveSettings']);
            Route::get('online-payments', [Api\PaymentController::class, 'index']);
            Route::post('online-payments/{id}/check', [Api\PaymentController::class, 'check'])->whereUuid('id');
            Route::post('event-registrations/{id}/pay-link', [Api\EventController::class, 'payLink'])->whereUuid('id');

            // Receipts and statements by SMS or e-mail (part 7d).
            Route::get('receipt-settings', [Api\ReceiptController::class, 'settings']);
            Route::put('receipt-settings', [Api\ReceiptController::class, 'saveSettings']);
            Route::get('receipts', [Api\ReceiptController::class, 'index']);
            Route::post('receipts/{id}/again', [Api\ReceiptController::class, 'again'])->whereUuid('id');
            Route::post('giving/{id}/send-receipt', [Api\ReceiptController::class, 'sendGift'])->whereUuid('id')->middleware('throttle:30,1');
            Route::post('members/{member}/send-statement', [Api\ReceiptController::class, 'sendStatement'])->whereUuid('member')->middleware('throttle:30,1');
            Route::post('statements/send', [Api\ReceiptController::class, 'sendStatements'])->middleware('throttle:5,1');

            // Notices and automatic reminders (part 6b).
            Route::get('message-reminders', [Api\MessageController::class, 'reminders']);
            Route::put('message-reminders/{kind}', [Api\MessageController::class, 'saveReminder'])->whereIn('kind', ['rota', 'event', 'birthday']);
            Route::get('announcements', [Api\AnnouncementController::class, 'index']);
            Route::get('announcements/options', [Api\AnnouncementController::class, 'options']);
            Route::get('announcements/sheet', [Api\AnnouncementController::class, 'sheet']);
            Route::post('announcements', [Api\AnnouncementController::class, 'store']);
            Route::get('announcements/{id}', [Api\AnnouncementController::class, 'show'])->whereUuid('id');
            Route::patch('announcements/{id}', [Api\AnnouncementController::class, 'update'])->whereUuid('id');
            Route::post('announcements/{id}/publish', [Api\AnnouncementController::class, 'publish'])->whereUuid('id');
            Route::post('announcements/{id}/withdraw', [Api\AnnouncementController::class, 'withdraw'])->whereUuid('id');

            // Groups and ministries (part 4).
            Route::get('groups/{id}', [Api\GroupController::class, 'show'])->whereUuid('id');
            Route::get('groups/{id}/candidates', [Api\GroupController::class, 'candidates'])->whereUuid('id');
            Route::post('groups/{id}/members', [Api\GroupController::class, 'join'])->whereUuid('id');
            Route::put('group-members/{id}/role', [Api\GroupController::class, 'role'])->whereUuid('id');
            Route::post('group-members/{id}/leave', [Api\GroupController::class, 'leave'])->whereUuid('id');
            Route::get('groups/{id}/register', [Api\GroupController::class, 'register'])->whereUuid('id');
            Route::post('groups/{id}/meetings', [Api\GroupController::class, 'meeting'])->whereUuid('id');
            Route::get('ministries', [Api\GroupController::class, 'ministries']);
            Route::post('ministries', [Api\GroupController::class, 'joinDepartment']);
            Route::put('ministries/{id}/role', [Api\GroupController::class, 'departmentRole'])->whereUuid('id');
            Route::post('ministries/{id}/leave', [Api\GroupController::class, 'leaveDepartment'])->whereUuid('id');
            Route::get('leaders', [Api\GroupController::class, 'leaders']);

            // Pastoral care and prayer requests (part 3).
            Route::get('care-cases', [Api\CareController::class, 'index']);
            Route::get('care-cases/options', [Api\CareController::class, 'options']);
            Route::get('care-cases/carers', [Api\CareController::class, 'carers']);
            Route::post('care-cases', [Api\CareController::class, 'store']);
            Route::get('care-cases/{id}', [Api\CareController::class, 'show'])->whereUuid('id');
            Route::patch('care-cases/{id}', [Api\CareController::class, 'update'])->whereUuid('id');
            Route::post('care-cases/{id}/carers', [Api\CareController::class, 'give'])->whereUuid('id');
            Route::post('care-carers/{id}/remove', [Api\CareController::class, 'takeOff'])->whereUuid('id');
            Route::post('care-cases/{id}/notes', [Api\CareController::class, 'note'])->whereUuid('id');
            Route::post('care-cases/{id}/close', [Api\CareController::class, 'close'])->whereUuid('id');
            Route::post('care-cases/{id}/reopen', [Api\CareController::class, 'reopen'])->whereUuid('id');
            Route::get('prayer-requests', [Api\PrayerController::class, 'index']);
            Route::get('prayer-requests/options', [Api\PrayerController::class, 'options']);
            Route::post('prayer-requests', [Api\PrayerController::class, 'store']);
            Route::post('prayer-requests/{id}/prayed', [Api\PrayerController::class, 'prayed'])->whereUuid('id');
            Route::post('prayer-requests/{id}/answered', [Api\PrayerController::class, 'answered'])->whereUuid('id');
            Route::post('prayer-requests/{id}/close', [Api\PrayerController::class, 'close'])->whereUuid('id');
            Route::post('prayer-requests/{id}/care-case', [Api\PrayerController::class, 'toCase'])->whereUuid('id');
            Route::get('prayer-chains', [Api\PrayerController::class, 'chains']);
            Route::get('prayer-chains/people', [Api\PrayerController::class, 'people']);
            Route::post('prayer-chains', [Api\PrayerController::class, 'storeChain']);
            Route::patch('prayer-chains/{id}', [Api\PrayerController::class, 'renameChain'])->whereUuid('id');
            Route::post('prayer-chains/{id}/close', [Api\PrayerController::class, 'closeChain'])->whereUuid('id');
            Route::post('prayer-chains/{id}/reopen', [Api\PrayerController::class, 'reopenChain'])->whereUuid('id');
            Route::put('prayer-chains/{id}/members', [Api\PrayerController::class, 'chainMembers'])->whereUuid('id');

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
