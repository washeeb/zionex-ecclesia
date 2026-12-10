<?php

namespace App\Notifications;

use App\Models\CareCase;
use Illuminate\Notifications\Notification;

/** The bell: someone was given a care case. Only its number and place: the bell is not a place for what was said. */
final class CareCaseGiven extends Notification
{
    public function __construct(private readonly CareCase $case, private readonly string $by) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $urgent = $this->case->urgent ? 'An urgent care case' : 'A care case';

        return ['kind' => 'care_case', 'care_case_id' => $this->case->id, 'title' => "{$urgent} for you", 'url' => '/care/'.$this->case->id,
            'body' => "{$this->by} gave you care case {$this->case->reference()} at {$this->case->unit->name}."];
    }
}
