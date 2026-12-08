<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

/** The bell: tells the SyncLytics support account that someone reported a problem. */
final class ProblemReported extends Notification
{
    public function __construct(private readonly string $by, private readonly string $message, private readonly ?string $page) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return ['kind' => 'problem_reported', 'title' => "{$this->by} reported a problem",
            'body' => mb_strimwidth($this->message, 0, 200, '…').($this->page ? " (on {$this->page})" : '')];
    }
}
