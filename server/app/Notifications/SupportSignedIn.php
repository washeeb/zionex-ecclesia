<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

/** The bell: tells the super admin and owners that the SyncLytics support account signed in. */
final class SupportSignedIn extends Notification
{
    public function __construct(private readonly string $name, private readonly ?string $ip, private readonly string $how) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return ['kind' => 'support_signed_in', 'title' => 'SyncLytics support signed in',
            'body' => "{$this->name} signed in ({$this->how}".($this->ip ? ", from {$this->ip}" : '').'). Everything the support account does is in the audit trail. You can switch it off under Staff.'];
    }
}
