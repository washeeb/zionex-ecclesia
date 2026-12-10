<?php

namespace App\Domain\Messages;

use App\Models\Church;
use App\Models\ChurchUnit;
use App\Models\Event;
use App\Models\Member;
use App\Models\Message;
use App\Models\MessageReminder;
use App\Models\Rota;
use App\Models\RotaSlot;
use App\Models\User;
use App\Security\Authorizer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use ZionEX\Platform\Audit\Actor;
use ZionEX\Platform\Audit\Recorder;

/**
 * Automatic reminders (part 6b): rota reminders, event reminders and birthday greetings. The church switches each
 * on (church.manage), with its channel, wording, how many days before, and the time of day. Once a day, at that time
 * in the church's own time zone, the system writes the messages: one per rota and day, one per event, one for the
 * day's birthdays. They then go like any other message: consent, the stop list and one-per-number all apply.
 */
final class Reminders
{
    public function __construct(private readonly Recorder $recorder, private readonly Authorizer $authz, private readonly Messaging $messaging) {}

    /** @return array<string, MessageReminder> by kind, those never set up as they would start */
    public function all(string $churchId): array
    {
        $saved = MessageReminder::query()->where('church_id', $churchId)->get()->keyBy('kind');
        $out = [];
        foreach (MessageReminder::KINDS as $kind => [, , $body]) {
            $out[$kind] = $saved[$kind] ?? new MessageReminder(['church_id' => $churchId, 'kind' => $kind, 'body' => $body,
                'days_before' => $kind === 'birthday' ? 0 : ($kind === 'event' ? 2 : 1)]);
        }

        return $out;
    }

    /** @param array<string, mixed> $d is_on, channel, days_before, send_time, body */
    public function save(User $by, string $kind, array $d): MessageReminder
    {
        if (! $this->authz->allows($by, 'church.manage')) {
            throw new MessagingException('Only those who keep the church\'s details may change the reminders.');
        }
        if (! isset(MessageReminder::KINDS[$kind])) {
            throw new MessagingException('There is no such reminder.');
        }
        $r = $this->all($by->church_id)[$kind];
        $channel = (string) ($d['channel'] ?? $r->channel);
        $body = trim((string) ($d['body'] ?? $r->body));
        $days = (int) ($d['days_before'] ?? $r->days_before);
        $time = (string) ($d['send_time'] ?? $r->send_time);
        if (! isset(Message::CHANNELS[$channel])) {
            throw new MessagingException('Choose SMS or e-mail.');
        }
        if ($body === '' || mb_strlen($body) > Messaging::SMS_MAX) {
            throw new MessagingException('Write the wording (at most '.Messaging::SMS_MAX.' characters).');
        }
        if ($kind !== 'birthday' && ($days < 0 || $days > 14)) {
            throw new MessagingException('Send it from 0 (the same day) to 14 days before.');
        }
        if (! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) {
            throw new MessagingException('Give the time of day as hours and minutes, like 07:00.');
        }
        $on = (bool) ($d['is_on'] ?? $r->is_on);
        if ($on && $channel === 'sms' && ! $this->messaging->settings($by->church_id)->smsReady()) {
            throw new MessagingException('Set up the SMS provider first (above), or send the reminder by e-mail.');
        }
        $r->fill(['is_on' => $on, 'channel' => $channel, 'body' => $body, 'days_before' => $kind === 'birthday' ? 0 : $days, 'send_time' => $time]);

        return $this->recorder->transaction(fn () => $this->recorder->save($by->actor(), $r, 'message_reminder.changed'));
    }

    /** Writes the day's reminders that are due (each kind once a day). @return int messages written */
    public function run(): int
    {
        $written = 0;
        foreach (MessageReminder::query()->where('is_on', true)->get() as $r) {
            $church = Church::query()->find($r->church_id);
            if (! $church) {
                continue;
            }
            $now = CarbonImmutable::now($church->timezone ?: config('app.timezone'));
            $today = $now->toDateString();
            if ($now->format('H:i') < $r->send_time || ($r->last_run_on && $r->last_run_on->toDateString() >= $today)) {
                continue;
            }
            // Taken once: another run at the same minute finds it done.
            $taken = MessageReminder::query()->whereKey($r->id)->where(fn ($q) => $q->whereNull('last_run_on')->orWhere('last_run_on', '<', $today))
                ->update(['last_run_on' => $today]);
            if (! $taken) {
                continue;
            }
            $day = CarbonImmutable::parse($today)->addDays($r->kind === 'birthday' ? 0 : $r->days_before);
            $written += match ($r->kind) {
                'rota' => $this->rotas($church, $r, $day),
                'event' => $this->events($church, $r, $day),
                'birthday' => $this->birthdays($church, $r, $day),
            };
        }

        return $written;
    }

    private function rotas(Church $church, MessageReminder $r, CarbonImmutable $day): int
    {
        $slots = RotaSlot::query()->where('church_id', $church->id)->whereDate('on', $day->toDateString())->whereIn('status', ['asked', 'confirmed'])->get()->groupBy('rota_id');
        $n = 0;
        foreach (Rota::query()->whereIn('id', $slots->keys())->with('unit')->get() as $rota) {
            $n += $this->write($church, $r, $rota->unit, $slots[$rota->id]->pluck('member_id'), ['{rota}' => $rota->name, '{date}' => self::day($day)],
                "{$rota->name} rota, ".self::day($day));
        }

        return $n;
    }

    private function events(Church $church, MessageReminder $r, CarbonImmutable $day): int
    {
        $tz = $church->timezone ?: config('app.timezone');
        $from = CarbonImmutable::parse($day->toDateString(), $tz)->startOfDay();
        $events = Event::query()->where('church_id', $church->id)->where('status', 'published')
            ->whereBetween('starts_at', [$from->utc(), $from->endOfDay()->utc()])->with('unit')->get();
        $n = 0;
        foreach ($events as $e) {
            $members = DB::table('event_registrations')->where('event_id', $e->id)->where('status', 'confirmed')->whereNotNull('member_id')->pluck('member_id');
            $when = self::day($day).', '.CarbonImmutable::parse($e->starts_at)->setTimezone($tz)->format('H:i');
            $n += $this->write($church, $r, $e->unit, $members, ['{event}' => $e->title, '{date}' => $when], "{$e->title}, {$when}");
        }

        return $n;
    }

    private function birthdays(Church $church, MessageReminder $r, CarbonImmutable $day): int
    {
        // 29 February birthdays are greeted on 28 February in other years.
        $dates = [$day->format('m-d')];
        if ($day->format('m-d') === '02-28' && ! $day->isLeapYear()) {
            $dates[] = '02-29';
        }
        $members = Member::query()->where('church_id', $church->id)->where('status', 'active')->whereNotNull('date_of_birth')
            ->whereIn(DB::raw("to_char(date_of_birth, 'MM-DD')"), $dates)->pluck('id');

        return $this->write($church, $r, $church->headOffice(), $members, ['{date}' => self::day($day)], 'Birthdays, '.self::day($day));
    }

    /** One message for these members, with the reminder's own words filled in; the rest is filled in per person. */
    private function write(Church $church, MessageReminder $r, ?ChurchUnit $unit, Collection $memberIds, array $fill, string $label): int
    {
        $ids = $memberIds->unique()->values()->all();
        if ($ids === [] || ! $unit) {
            return 0;
        }
        $actor = Actor::system($church->id, 'Reminders', 'queue');
        $this->recorder->transaction(fn () => $this->recorder->save($actor, new Message([
            'church_id' => $church->id, 'unit_id' => $unit->id, 'channel' => $r->channel,
            'subject' => $r->channel === 'email' ? mb_substr(match ($r->kind) {
                'birthday' => 'Happy birthday',
                default => 'A reminder: '.$label,
            }, 0, 150) : null,
            'body' => strtr($r->body, $fill), 'audience' => ['members' => $ids], 'audience_label' => mb_substr($label, 0, 250), 'send_at' => now(),
            'provider' => $r->channel === 'sms' ? $this->messaging->settings($church->id)->sms_provider : null, 'created_by' => null, 'made_by' => $r->kind,
        ]), 'message.written'));

        return 1;
    }

    private static function day(CarbonImmutable $d): string
    {
        return $d->format('l j F');
    }
}
