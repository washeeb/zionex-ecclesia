<?php

namespace App\Notifications;

use App\Models\PrayerRequest;
use Illuminate\Notifications\Notification;

/** The bell: a new request for a prayer chain. Not the request itself; it is read on the prayer page, where reads are recorded. */
final class PrayerRequestSent extends Notification
{
    public function __construct(private readonly PrayerRequest $request) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return ['kind' => 'prayer_request', 'prayer_request_id' => $this->request->id, 'title' => 'A new prayer request',
            'url' => '/prayer', 'body' => $this->request->chain ? 'For the '.$this->request->chain->name.' prayer chain.' : 'Sent from the member app.'];
    }
}
