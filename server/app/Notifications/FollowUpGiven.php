<?php

namespace App\Notifications;

use App\Models\FollowUp;
use Illuminate\Notifications\Notification;

/** The bell: someone was given a follow-up. Only the member's number and first name, as a reminder. */
final class FollowUpGiven extends Notification
{
    public function __construct(private readonly FollowUp $followUp, private readonly string $by) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $m = $this->followUp->member;
        $what = strtolower(FollowUp::KINDS[$this->followUp->kind] ?? 'follow-up');

        return ['kind' => 'follow_up', 'member_id' => $m->id, 'title' => "A {$what} for you to make", 'url' => '/follow-ups',
            'body' => "{$this->by} asked you to follow up {$m->first_name} ({$m->reference()}) by {$this->followUp->due_on->format('j M')}."];
    }
}
