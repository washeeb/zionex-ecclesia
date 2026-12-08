<?php

namespace App\Security;

use App\Domain\Staff\StaffService;
use App\Models\User;
use App\Notifications\SupportSignedIn;
use Illuminate\Support\Facades\Notification;

/** When the SyncLytics support account signs in, the church's super admin and owners hear of it (owner decision 2026-12-08). */
final class SupportAlert
{
    public static function signedIn(User $user, string $how): void
    {
        $staff = app(StaffService::class);
        if ($staff->isSupport($user)) {
            Notification::send($staff->leadersToTell($user->church_id), new SupportSignedIn($user->name, request()?->ip(), $how));
        }
    }
}
