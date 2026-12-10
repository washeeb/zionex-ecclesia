<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** A reminder the church switched on: the system writes the message each day at the set time. */
class MessageReminder extends Model
{
    use HasUuids;

    public const KINDS = [
        'rota' => ['Rota reminders', 'To those on a rota (asked or confirmed), the set number of days before.',
            'Hello {first_name}, a reminder: you are on the {rota} rota at {assembly} on {date}. Thank you for serving!'],
        'event' => ['Event reminders', 'To members registered for an event, the set number of days before it starts.',
            'Hello {first_name}, a reminder: {event} is on {date}. We look forward to seeing you.'],
        'birthday' => ['Birthday greetings', 'To members on their birthday.',
            'Happy birthday, {first_name}! {church} celebrates you today. God bless you.'],
    ];

    protected $guarded = ['id', 'version'];

    protected $attributes = ['version' => 1, 'is_on' => false, 'channel' => 'sms', 'days_before' => 1, 'send_time' => '07:00'];

    protected function casts(): array
    {
        return ['is_on' => 'boolean', 'last_run_on' => 'date:Y-m-d'];
    }
}
