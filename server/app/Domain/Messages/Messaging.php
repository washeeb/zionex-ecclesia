<?php

namespace App\Domain\Messages;

use App\Domain\Messages\Gateways\Gateways;
use App\Http\Controllers\Api\MemberController;
use App\Models\Church;
use App\Models\ChurchGroup;
use App\Models\ChurchUnit;
use App\Models\Department;
use App\Models\JourneyStage;
use App\Models\Member;
use App\Models\Message;
use App\Models\MessageOptOut;
use App\Models\MessageRecipient;
use App\Models\MessageSetting;
use App\Models\MessageTemplate;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Security\Authorizer;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Throwable;
use ZionEX\Platform\Audit\Actor;
use ZionEX\Platform\Audit\Recorder;
use ZionEX\Platform\Support\Words;

/**
 * Messages to members (part 6a): SMS through the church's provider (Hubtel, Arkesel, mNotify or Twilio) and e-mail
 * through the server's mail settings.
 *  - messages.send at a place: message the members there (a role held for one group or department: its members only).
 *  - church.manage (church-wide): the message settings and provider keys; taking a number off the stop list.
 * Who gets a message is worked out when it goes, not when it is written: someone who joined the group since is
 * included, someone who said no since is not. Nobody gets the same message twice on one number.
 * Members who said no to messages never get one; with the "agreed" rule, neither do those never asked. Numbers and
 * addresses on the stop list never get one. Delivery is asked of the provider for three days after sending.
 */
final class Messaging
{
    public const PLACEHOLDERS = ['{first_name}' => 'First name', '{name}' => 'Full name', '{assembly}' => 'Their assembly', '{church}' => 'The church\'s name'];

    public const SMS_MAX = 640;

    public const EMAIL_MAX = 20000;

    /** How long sending may stall before the next run takes the message over. */
    private const STALE_MINUTES = 10;

    public function __construct(private readonly Recorder $recorder, private readonly Authorizer $authz, private readonly Gateways $gateways) {}

    // ---- Settings --------------------------------------------------------------------------------------------------

    public function settings(string $churchId): MessageSetting
    {
        return MessageSetting::query()->firstOrNew(['church_id' => $churchId]);
    }

    /** @param array<string, mixed> $d sms_provider, sms_sender, keys (blank = keep), country_code, audience_rule */
    public function saveSettings(User $by, array $d): MessageSetting
    {
        $this->mustRun($by);
        $s = $this->settings($by->church_id);
        $provider = ($d['sms_provider'] ?? null) ?: null;
        if ($provider !== null && ! isset(MessageSetting::PROVIDERS[$provider])) {
            throw new MessagingException('Choose one of the SMS providers.');
        }
        $sender = trim((string) ($d['sms_sender'] ?? ''));
        if ($provider !== null) {
            $twilioSender = $provider === 'twilio' && preg_match('/^(\+\d{8,15}|MG[0-9a-fA-F]{32})$/', $sender);
            if (! $twilioSender && ! preg_match('/^[A-Za-z0-9][A-Za-z0-9 .\-]{0,10}$/', $sender)) {
                throw new MessagingException($provider === 'twilio'
                    ? 'The sender is a Twilio number (+…), a Messaging Service (MG…), or a sender name of up to 11 letters and digits.'
                    : 'The sender name is up to 11 letters and digits, as approved by the provider.');
            }
        }
        $keys = [];
        $old = $s->sms_provider === $provider ? (array) $s->credentials : [];
        foreach (MessageSetting::KEYS[$provider] ?? [] as $key => $label) {
            $value = trim((string) ($d['keys'][$key] ?? ''));
            $keys[$key] = $value !== '' ? $value : ($old[$key] ?? null);
            if (blank($keys[$key])) {
                throw new MessagingException("Enter the {$label} from your ".MessageSetting::PROVIDERS[$provider].' account.');
            }
        }
        $code = preg_replace('/\D/', '', (string) ($d['country_code'] ?? $s->country_code));
        if (strlen($code) < 1 || strlen($code) > 3) {
            throw new MessagingException('The country code is 1 to 3 digits (233 for Ghana).');
        }
        $rule = (string) ($d['audience_rule'] ?? $s->audience_rule);
        if (! isset(MessageSetting::AUDIENCE_RULES[$rule])) {
            throw new MessagingException('Choose who gets messages.');
        }
        $s->fill(['sms_provider' => $provider, 'sms_sender' => $provider ? $sender : null, 'credentials' => $provider ? $keys : null,
            'country_code' => $code, 'audience_rule' => $rule]);

        return $this->recorder->transaction(fn () => $this->recorder->save($by->actor(), $s, 'message_settings.changed'));
    }

    /** Sends one SMS to check the settings; the provider's answer comes back as is. */
    public function testSms(User $by, string $number): string
    {
        $this->mustRun($by);
        $s = $this->settings($by->church_id);
        $to = Phone::normalise($number, $s->country_code);
        if ($to === null) {
            throw new MessagingException('That is not a phone number.');
        }
        $church = Church::query()->findOrFail($by->church_id);
        $result = $this->gateways->for($s)->send($s->sms_sender, [['to' => $to, 'text' => "Test from {$church->name}: SMS messages are set up."]])[0];
        $this->recorder->transaction(fn () => $this->recorder->audit->recordRef($by->actor(), 'message_settings.tested', 'message_setting', $s->id ?? $by->church_id,
            ['result' => [null, $result['ok'] ? 'sent' : 'refused']]));
        if (! $result['ok']) {
            throw new MessagingException($result['error'] ?? 'The provider did not take the message.');
        }

        return MessageSetting::PROVIDERS[$s->sms_provider].' took the message'.($result['ref'] ? " (reference {$result['ref']})" : '').'. It should arrive in a minute.';
    }

    public function balance(User $by): ?string
    {
        $this->mustRun($by);

        return $this->gateways->for($this->settings($by->church_id))->balance();
    }

    public static function emailReady(): bool
    {
        return ! in_array(config('mail.default'), ['log', 'array', null], true);
    }

    // ---- Who may be messaged -----------------------------------------------------------------------------------------

    /** The places the person may send from (their roles' places and those under them; group and department roles too). @return list<string> */
    public function places(User $me): array
    {
        return $this->authz->reach($me, 'messages.send', true);
    }

    /** Members the person may message: all at their places, or only the group's or department's for a role held for one. */
    public function reachable(User $me): Builder
    {
        $wide = $this->authz->reach($me, 'messages.send');
        $narrow = $me->is_active ? $me->roleAssignments()->where(fn ($q) => $q->whereNotNull('group_id')->orWhereNotNull('department_id'))->with('role', 'unit')->get()
            ->filter(fn (RoleAssignment $a) => $a->role && Authorizer::grants($a->role, 'messages.send')) : collect();

        return Member::query()->where('members.church_id', $me->church_id)->where(function ($w) use ($wide, $narrow) {
            $w->whereIn('members.unit_id', $wide);
            foreach ($narrow as $a) {
                if ($a->group_id) {
                    $w->orWhereExists(fn ($g) => $g->from('group_members')->whereColumn('group_members.member_id', 'members.id')
                        ->where('group_members.group_id', $a->group_id)->whereNull('group_members.left_on'));
                } elseif ($a->unit) {
                    $under = MemberController::placesUnder($a->unit);
                    $w->orWhereExists(fn ($d) => $d->from('department_members')->whereColumn('department_members.member_id', 'members.id')
                        ->where('department_members.department_id', $a->department_id)->whereIn('department_members.unit_id', $under)
                        ->whereNull('department_members.left_on'));
                }
            }
        });
    }

    /**
     * The members a message is meant for: active members the sender may reach at $from and below, who are in any of
     * the chosen places, groups, departments or people (everyone there when none is chosen), of the chosen stages and
     * gender.
     *
     * @param  array<string, mixed>  $a  places, groups, departments, members, stages (uuid lists), gender
     */
    public function audience(User $me, ChurchUnit $from, array $a): Builder
    {
        $a = $this->cleanAudience($me, $a);
        $query = $this->reachable($me)->where('members.status', 'active')->whereIn('members.unit_id', MemberController::placesUnder($from));
        if ($a['places'] || $a['groups'] || $a['departments'] || $a['members']) {
            $query->where(function ($w) use ($a) {
                if ($a['places']) {
                    $under = ChurchUnit::query()->whereIn('id', $a['places'])->get()->flatMap(fn (ChurchUnit $u) => MemberController::placesUnder($u))->unique()->values()->all();
                    $w->orWhereIn('members.unit_id', $under);
                }
                if ($a['groups']) {
                    $w->orWhereExists(fn ($g) => $g->from('group_members')->whereColumn('group_members.member_id', 'members.id')
                        ->whereIn('group_members.group_id', $a['groups'])->whereNull('group_members.left_on'));
                }
                if ($a['departments']) {
                    $w->orWhereExists(fn ($d) => $d->from('department_members')->whereColumn('department_members.member_id', 'members.id')
                        ->whereIn('department_members.department_id', $a['departments'])->whereNull('department_members.left_on'));
                }
                if ($a['members']) {
                    $w->orWhereIn('members.id', $a['members']);
                }
            });
        }

        $today = CarbonImmutable::today();

        return $query->when($a['stages'], fn ($q, $v) => $q->whereIn('members.journey_stage_id', $v))
            ->when($a['gender'], fn ($q, $v) => $q->where('members.gender', $v))
            // Ages from the date of birth: those with none are left out when an age is asked for.
            ->when($a['age_min'] !== null, fn ($q) => $q->where('members.date_of_birth', '<=', $today->subYears($a['age_min'])->toDateString()))
            ->when($a['age_max'] !== null, fn ($q) => $q->where('members.date_of_birth', '>', $today->subYears($a['age_max'] + 1)->toDateString()))
            // Not checked in at any service for so many weeks (or never).
            ->when($a['absent_weeks'], fn ($q, $w) => $q->whereNotExists(fn ($x) => $x->from('attendances')->whereColumn('attendances.member_id', 'members.id')
                ->whereNull('attendances.removed_at')->where('attendances.checked_in_at', '>=', now()->subWeeks($w))));
    }

    /** A short description of who a message is for, for lists. */
    public function describe(User $me, ChurchUnit $from, array $a): string
    {
        $a = $this->cleanAudience($me, $a);
        $who = [
            ...ChurchUnit::query()->whereIn('id', $a['places'])->orderBy('name')->pluck('name')->all(),
            ...ChurchGroup::query()->whereIn('id', $a['groups'])->orderBy('name')->pluck('name')->all(),
            ...Department::query()->whereIn('id', $a['departments'])->orderBy('name')->pluck('name')->all(),
        ];
        if ($a['members']) {
            $who[] = Words::count(count($a['members']), 'person', 'people');
        }
        $label = $who === [] ? "Everyone at {$from->name}" : implode(', ', $who);
        $stages = JourneyStage::query()->whereIn('id', $a['stages'])->orderBy('position')->pluck('name')->all();
        if ($stages) {
            $label .= ' · '.implode(', ', $stages);
        }
        if ($a['gender']) {
            $label .= $a['gender'] === 'female' ? ' · women' : ' · men';
        }
        if ($a['age_min'] !== null || $a['age_max'] !== null) {
            $label .= ' · '.match (true) {
                $a['age_max'] === null => "aged {$a['age_min']} and over",
                $a['age_min'] === null => "aged up to {$a['age_max']}",
                default => "aged {$a['age_min']} to {$a['age_max']}",
            };
        }
        if ($a['absent_weeks']) {
            $label .= " · not seen for {$a['absent_weeks']} weeks";
        }

        return Str::limit($label, 250);
    }

    /**
     * Who on the list gets the message, and why the others do not.
     *
     * @return list<array{member: Member, address: ?string, skip: ?string}>
     */
    public function plan(string $churchId, string $channel, Collection $members): array
    {
        $s = $this->settings($churchId);
        $stopped = MessageOptOut::query()->where('church_id', $churchId)->where('channel', $channel)->pluck('address')->flip();
        $consent = $this->consents($members->pluck('id')->all());
        $seen = [];
        $out = [];
        foreach ($members->sortBy(fn (Member $m) => mb_strtolower($m->last_name.' '.$m->first_name.' '.$m->number)) as $m) {
            $address = $channel === 'sms' ? Phone::normalise($m->phone, $s->country_code) : self::email($m->email);
            $said = $consent[$m->id] ?? null;
            $skip = match (true) {
                $address === null => 'no_address',
                $said === false => 'refused',
                $s->audience_rule === 'agreed' && $said !== true => 'not_agreed',
                isset($stopped[$address]) => 'opted_out',
                isset($seen[$address]) => 'same_address',
                default => null,
            };
            if ($skip === null) {
                $seen[$address] = true;
            }
            $out[] = ['member' => $m, 'address' => $address, 'skip' => $skip];
        }

        return $out;
    }

    /** @return array{total: int, will_get: int, skipped: array<string, int>, parts: int, sample: list<string>} */
    public function preview(User $me, ChurchUnit $from, string $channel, array $audience, string $body): array
    {
        $this->mustSendFrom($me, $from);
        $plan = $this->plan($me->church_id, $channel, $this->audience($me, $from, $audience)->get());
        $getting = array_values(array_filter($plan, fn ($p) => $p['skip'] === null));
        $skipped = [];
        foreach ($plan as $p) {
            if ($p['skip']) {
                $skipped[$p['skip']] = ($skipped[$p['skip']] ?? 0) + 1;
            }
        }
        $church = Church::query()->findOrFail($me->church_id);
        $parts = 0;
        if ($channel === 'sms') {
            foreach ($getting as $p) {
                $parts += SmsText::measure(self::render($body, $p['member'], $church))['parts'];
            }
        }

        return ['total' => count($plan), 'will_get' => count($getting), 'skipped' => $skipped, 'parts' => $parts,
            'sample' => array_map(fn ($p) => $p['member']->first_name.' '.$p['member']->last_name, array_slice($getting, 0, 8))];
    }

    // ---- Writing and sending ----------------------------------------------------------------------------------------

    /** @param array<string, mixed> $d channel, subject, body, audience, send_at (null = now) */
    public function compose(User $me, ChurchUnit $from, array $d): Message
    {
        $this->mustSendFrom($me, $from);
        $channel = (string) ($d['channel'] ?? '');
        if (! isset(Message::CHANNELS[$channel])) {
            throw new MessagingException('Choose SMS or e-mail.');
        }
        $body = trim((string) ($d['body'] ?? ''));
        $subject = trim((string) ($d['subject'] ?? '')) ?: null;
        if ($body === '') {
            throw new MessagingException('Write the message.');
        }
        if ($channel === 'sms' && mb_strlen($body) > self::SMS_MAX) {
            throw new MessagingException('An SMS is at most '.self::SMS_MAX.' characters (about four texts).');
        }
        if ($channel === 'email' && (mb_strlen($body) > self::EMAIL_MAX || $subject === null || mb_strlen($subject) > 150)) {
            throw new MessagingException('An e-mail needs a subject (up to 150 characters) and at most '.self::EMAIL_MAX.' characters.');
        }
        $settings = $this->settings($me->church_id);
        if ($channel === 'sms' && ! $settings->smsReady()) {
            throw new MessagingException('Set up an SMS provider first (Messages → Message settings).');
        }
        $sendAt = filled($d['send_at'] ?? null) ? CarbonImmutable::parse($d['send_at']) : CarbonImmutable::now();
        if ($sendAt->lt(now()->subMinutes(5)) || $sendAt->gt(now()->addDays(90))) {
            throw new MessagingException('Send it now, or at a time in the next 90 days.');
        }
        $audience = $this->cleanAudience($me, (array) ($d['audience'] ?? []));
        $preview = $this->preview($me, $from, $channel, $audience, $body);
        if ($preview['will_get'] === 0) {
            throw new MessagingException('Nobody on this list can get it'.($preview['total'] ? ': see why under "Who gets it".' : '.'));
        }

        return $this->recorder->transaction(fn () => $this->recorder->save($me->actor(), new Message([
            'church_id' => $me->church_id, 'unit_id' => $from->id, 'channel' => $channel, 'subject' => $channel === 'email' ? $subject : null, 'body' => $body,
            'audience' => $audience, 'audience_label' => $this->describe($me, $from, $audience), 'send_at' => $sendAt,
            'provider' => $channel === 'sms' ? $settings->sms_provider : null, 'created_by' => $me->id,
        ]), $sendAt->gt(now()) ? 'message.scheduled' : 'message.written'));
    }

    public function cancel(User $me, Message $m, string $reason): Message
    {
        $this->mustSee($me, $m);
        $reason = trim($reason);
        if ($m->status !== 'scheduled' && $m->status !== 'failed') {
            throw new MessagingException('Only a message that has not gone, or that stopped, can be cancelled.');
        }
        if (mb_strlen($reason) < 3) {
            throw new MessagingException('Say why it is cancelled.');
        }
        $m->fill(['status' => 'cancelled', 'cancelled_by' => $me->id, 'cancel_reason' => mb_substr($reason, 0, 255)]);

        return $this->recorder->transaction(function () use ($me, $m, $reason) {
            $m->recipients()->where('status', 'queued')->update(['status' => 'skipped', 'done_at' => now()]);

            return $this->recorder->save($me->actor(), $m, 'message.cancelled', $reason);
        });
    }

    /** A message that stopped (no credit, provider down) goes on from where it stopped. */
    public function retry(User $me, Message $m): Message
    {
        $this->mustSee($me, $m);
        if ($m->status !== 'failed') {
            throw new MessagingException('Only a message that stopped can be sent again.');
        }
        $settings = $this->settings($m->church_id);
        $m->fill(['status' => 'scheduled', 'send_at' => now(), 'error' => null, 'provider' => $m->channel === 'sms' ? $settings->sms_provider : null]);

        return $this->recorder->transaction(fn () => $this->recorder->save($me->actor(), $m, 'message.retried'));
    }

    /** An address as Zoe keeps it (a phone number in full international form, an e-mail address in lower case), or null. */
    public function address(string $churchId, string $channel, ?string $raw): ?string
    {
        return $channel === 'sms' ? Phone::normalise($raw, $this->settings($churchId)->country_code) : self::email($raw);
    }

    /**
     * Why a receipt or statement may not go to this address (part 7d), or null when it may. A receipt is something the
     * giver needs, so the church's "agreed" rule for news does not hold it back; a member who said no to messages, or
     * an address on the stop list, still gets none.
     */
    public function receiptBlocked(string $churchId, string $channel, ?string $address, ?string $memberId): ?string
    {
        return match (true) {
            $address === null => 'no_address',
            $memberId !== null && ($this->consents([$memberId])[$memberId] ?? null) === false => 'refused',
            MessageOptOut::query()->where('church_id', $churchId)->where('channel', $channel)->where('address', $address)->exists() => 'opted_out',
            default => null,
        };
    }

    /** Sends the messages that are due (and takes over any whose sending stalled). @return int how many were taken */
    public function sendDue(int $max = 20): int
    {
        $ids = Message::query()->where(fn ($q) => $q->where('status', 'scheduled')->where('send_at', '<=', now()))
            ->orWhere(fn ($q) => $q->where('status', 'sending')->where('claimed_at', '<', now()->subMinutes(self::STALE_MINUTES)))
            ->orderBy('send_at')->limit($max)->pluck('id');
        $taken = 0;
        foreach ($ids as $id) {
            $taken += $this->send($id) ? 1 : 0;
        }

        return $taken;
    }

    /** Sends one message, unless another run has it. */
    public function send(string $id): bool
    {
        $claimed = Message::query()->whereKey($id)->where(fn ($w) => $w->where(fn ($q) => $q->where('status', 'scheduled')->where('send_at', '<=', now()))
            ->orWhere(fn ($q) => $q->where('status', 'sending')->where('claimed_at', '<', now()->subMinutes(self::STALE_MINUTES))))
            ->update(['status' => 'sending', 'claimed_at' => now()]);
        if ($claimed === 0) {
            return false;
        }
        $m = Message::query()->with('creator', 'unit')->findOrFail($id);
        $actor = Actor::system($m->church_id, 'Messages', 'queue');
        try {
            if (! $m->recipients()->exists()) {
                $this->resolve($m);
            }
            $m->channel === 'sms' ? $this->sendSms($m) : $this->sendEmails($m);
            $m->fill(['status' => 'sent', 'finished_at' => now(), 'error' => null]);
            $this->recorder->transaction(fn () => $this->recorder->save($actor, $m, 'message.sent'));
        } catch (MessagingException $e) {
            $m->fill(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500)]);
            $this->recorder->transaction(fn () => $this->recorder->save($actor, $m, 'message.stopped'));
        }

        return true;
    }

    /** Works out who the message goes to, as its writer may reach them now. */
    private function resolve(Message $m): void
    {
        $church = Church::query()->findOrFail($m->church_id);
        // A reminder names its people itself (those on the rota, registered, or with a birthday): no writer's reach.
        $members = $m->made_by === 'person'
            ? $this->audience($m->creator, $m->unit, (array) $m->audience)->with('unit')->get()
            : Member::query()->where('church_id', $m->church_id)->where('status', 'active')->whereIn('id', (array) ($m->audience['members'] ?? []))->with('unit')->get();
        $rows = [];
        foreach ($this->plan($m->church_id, $m->channel, $members) as $p) {
            $rows[] = ['id' => (string) Str::uuid7(), 'church_id' => $m->church_id, 'message_id' => $m->id, 'member_id' => $p['member']->id,
                'address' => $p['skip'] === 'no_address' ? null : $p['address'], 'status' => $p['skip'] ? 'skipped' : 'queued', 'skip_reason' => $p['skip'],
                'parts' => $m->channel === 'sms' && ! $p['skip'] ? SmsText::measure(self::render($m->body, $p['member'], $church))['parts'] : 1,
                'created_at' => now(), 'done_at' => $p['skip'] ? now() : null];
        }
        if (! array_filter($rows, fn ($r) => $r['status'] === 'queued')) {
            throw new MessagingException('Nobody on the list could get it when it was due (numbers, consent, or the sender\'s roles changed).');
        }
        DB::transaction(function () use ($rows) {
            foreach (array_chunk($rows, 500) as $chunk) {
                MessageRecipient::query()->insert($chunk);
            }
        });
    }

    private function sendSms(Message $m): void
    {
        $settings = $this->settings($m->church_id);
        if ($settings->sms_provider !== $m->provider) {
            throw new MessagingException('The SMS provider was changed after this message was written. Send it again to use the new one.');
        }
        $gateway = $this->gateways->for($settings);
        $church = Church::query()->findOrFail($m->church_id);
        while (($chunk = $m->recipients()->where('status', 'queued')->with('member.unit')->orderBy('id')->limit(100)->get())->isNotEmpty()) {
            $results = $gateway->send($settings->sms_sender, $chunk->map(fn (MessageRecipient $r) => ['to' => $r->address, 'text' => self::render($m->body, $r->member, $church)])->all());
            DB::transaction(function () use ($chunk, $results, $m) {
                foreach ($chunk->values() as $i => $r) {
                    $res = $results[$i] ?? ['ok' => false, 'ref' => null, 'error' => 'No answer from the provider.'];
                    $r->fill($res['ok'] ? ['status' => 'sent', 'provider_ref' => $res['ref'], 'sent_at' => now()]
                        : ['status' => 'failed', 'error' => mb_substr((string) $res['error'], 0, 255), 'sent_at' => now(), 'done_at' => now()])->save();
                }
                Message::query()->whereKey($m->id)->update(['claimed_at' => now()]);
            });
        }
    }

    private function sendEmails(Message $m): void
    {
        $church = Church::query()->findOrFail($m->church_id);
        while (($chunk = $m->recipients()->where('status', 'queued')->with('member.unit')->orderBy('id')->limit(50)->get())->isNotEmpty()) {
            foreach ($chunk as $r) {
                $stop = URL::signedRoute('messages.stop', ['recipient' => $r->id]);
                $text = self::render($m->body, $r->member, $church)."\n\n--\n{$church->name}\nTo stop e-mails from {$church->name}, open this link: {$stop}";
                try {
                    Mail::raw($text, function ($mail) use ($r, $m, $church) {
                        $mail->to($r->address)->subject(self::render((string) $m->subject, $r->member, $church))
                            ->from((string) config('mail.from.address'), $church->name);
                        if ($church->email) {
                            $mail->replyTo($church->email, $church->name);
                        }
                    });
                } catch (Throwable $e) {
                    report($e);
                    throw new MessagingException('The e-mail server refused to send: '.Str::limit($e->getMessage(), 200).' Check the server\'s mail settings, then send again.');
                }
                $r->fill(['status' => 'sent', 'sent_at' => now(), 'done_at' => now()])->save();
            }
            Message::query()->whereKey($m->id)->update(['claimed_at' => now()]);
        }
    }

    /** Asks the provider what became of SMS sent in the last three days. @return int how many were settled */
    public function checkDeliveries(int $max = 300): int
    {
        $rows = MessageRecipient::query()->where('status', 'sent')->whereNotNull('provider_ref')
            ->where('sent_at', '<=', now()->subMinute())->where('sent_at', '>=', now()->subDays(3))
            ->where(fn ($q) => $q->whereNull('checked_at')->orWhere('checked_at', '<', now()->subMinutes(5)))
            ->whereHas('message', fn ($q) => $q->where('channel', 'sms'))
            ->with('message')->orderByRaw('checked_at nulls first')->limit($max)->get();
        $settled = 0;
        foreach ($rows->groupBy(fn (MessageRecipient $r) => $r->church_id.'|'.$r->message->provider) as $group) {
            $settings = $this->settings($group->first()->church_id);
            $ids = $group->pluck('id');
            if ($settings->sms_provider !== $group->first()->message->provider || ! $settings->smsReady()) {
                MessageRecipient::query()->whereIn('id', $ids)->update(['checked_at' => now()]);

                continue;
            }
            try {
                $states = $this->gateways->for($settings)->status($group->values()->map(fn (MessageRecipient $r) => ['ref' => $r->provider_ref, 'to' => $r->address])->all());
            } catch (MessagingException $e) {
                report($e);
                MessageRecipient::query()->whereIn('id', $ids)->update(['checked_at' => now()]);

                continue;
            }
            foreach ($group->values() as $i => $r) {
                $state = $states[$i]['state'] ?? null;
                $r->fill($state ? ['status' => $state, 'error' => $states[$i]['error'] ? mb_substr($states[$i]['error'], 0, 255) : null, 'done_at' => now(), 'checked_at' => now()]
                    : ['checked_at' => now()])->save();
                $settled += $state ? 1 : 0;
            }
        }

        return $settled;
    }

    public static function render(string $text, ?Member $m, Church $church): string
    {
        return strtr($text, ['{first_name}' => $m?->first_name ?? '', '{name}' => trim(($m?->first_name ?? '').' '.($m?->last_name ?? '')),
            '{assembly}' => $m?->unit?->name ?? '', '{church}' => $church->name]);
    }

    // ---- The stop list ------------------------------------------------------------------------------------------------

    public function stop(User $by, string $channel, string $address, ?string $note): MessageOptOut
    {
        if (! $this->authz->holdsAnywhere($by, 'messages.send')) {
            throw new MessagingException('You may not do that.');
        }
        if (! isset(Message::CHANNELS[$channel])) {
            throw new MessagingException('Choose SMS or e-mail.');
        }
        $clean = $channel === 'sms' ? Phone::normalise($address, $this->settings($by->church_id)->country_code) : self::email($address);
        if ($clean === null) {
            throw new MessagingException($channel === 'sms' ? 'That is not a phone number.' : 'That is not an e-mail address.');
        }
        if (MessageOptOut::query()->where('church_id', $by->church_id)->where('channel', $channel)->where('address', $clean)->exists()) {
            throw new MessagingException('That '.($channel === 'sms' ? 'number' : 'address').' is already on the stop list.');
        }

        return $this->recorder->transaction(fn () => $this->recorder->save($by->actor(), new MessageOptOut(['church_id' => $by->church_id, 'channel' => $channel,
            'address' => $clean, 'member_id' => $this->memberWith($by->church_id, $channel, $clean)?->id, 'how' => 'by_hand',
            'note' => trim((string) $note) ?: null, 'recorded_by' => $by->id]), 'message_opt_out.added'));
    }

    /** Off the stop list again (they asked to hear from the church again): only those who keep the settings. */
    public function unstop(User $by, MessageOptOut $o, string $reason): void
    {
        $this->mustRun($by);
        if (mb_strlen(trim($reason)) < 3) {
            throw new MessagingException('Say why they may get messages again (for example, they asked in person).');
        }
        $this->recorder->transaction(function () use ($by, $o, $reason) {
            $this->recorder->audit->recordRef($by->actor(), 'message_opt_out.removed', 'message_opt_out', $o->id, ['channel' => [$o->channel, null]], trim($reason));
            $o->delete();
        });
    }

    /** The link at the foot of an e-mail: that address gets no more e-mails. */
    public function stopByLink(MessageRecipient $r): void
    {
        if (! $r->address || MessageOptOut::query()->where('church_id', $r->church_id)->where('channel', 'email')->where('address', $r->address)->exists()) {
            return;
        }
        $actor = Actor::system($r->church_id, 'E-mail stop link', 'web');
        $this->recorder->transaction(fn () => $this->recorder->save($actor, new MessageOptOut(['church_id' => $r->church_id, 'channel' => 'email',
            'address' => $r->address, 'member_id' => $r->member_id, 'how' => 'link']), 'message_opt_out.added'));
    }

    // ---- Saved wordings -------------------------------------------------------------------------------------------------

    /** @param array<string, mixed> $d name, channel, subject, body, is_active */
    public function saveTemplate(User $by, ?MessageTemplate $t, array $d): MessageTemplate
    {
        if (! $this->authz->holdsAnywhere($by, 'messages.send')) {
            throw new MessagingException('You may not do that.');
        }
        $name = trim((string) ($d['name'] ?? ''));
        $channel = (string) ($d['channel'] ?? $t?->channel ?? '');
        $body = trim((string) ($d['body'] ?? ''));
        if ($name === '' || mb_strlen($name) > 100) {
            throw new MessagingException('Give the wording a name (up to 100 characters).');
        }
        if (! isset(Message::CHANNELS[$channel])) {
            throw new MessagingException('Choose SMS or e-mail.');
        }
        if ($body === '' || mb_strlen($body) > ($channel === 'sms' ? self::SMS_MAX : self::EMAIL_MAX)) {
            throw new MessagingException('Write the wording (an SMS is at most '.self::SMS_MAX.' characters).');
        }
        if (MessageTemplate::query()->where('church_id', $by->church_id)->whereRaw('lower(name) = ?', [mb_strtolower($name)])
            ->when($t, fn ($q) => $q->whereKeyNot($t->id))->exists()) {
            throw new MessagingException('There is already a wording with that name.');
        }
        $t ??= new MessageTemplate(['church_id' => $by->church_id, 'created_by' => $by->id]);
        $t->fill(['name' => $name, 'channel' => $channel, 'subject' => $channel === 'email' ? (trim((string) ($d['subject'] ?? '')) ?: null) : null,
            'body' => $body, 'is_active' => (bool) ($d['is_active'] ?? true)]);

        return $this->recorder->transaction(fn () => $this->recorder->save($by->actor(), $t, $t->exists ? 'message_template.changed' : 'message_template.added'));
    }

    // ---- Checks ---------------------------------------------------------------------------------------------------------

    public function mayRun(User $me): bool
    {
        return $this->authz->allows($me, 'church.manage');
    }

    /** A message shows to its writer and to those who send messages at its place. */
    public function maySee(User $me, Message $m): bool
    {
        return $m->church_id === $me->church_id && ($m->created_by === $me->id || in_array($m->unit_id, $this->authz->reach($me, 'messages.send'), true));
    }

    private function mustRun(User $me): void
    {
        if (! $this->mayRun($me)) {
            throw new MessagingException('Only those who keep the church\'s details may change the message settings.');
        }
    }

    private function mustSee(User $me, Message $m): void
    {
        if (! $this->maySee($me, $m)) {
            throw new MessagingException('You may not do that.');
        }
    }

    private function mustSendFrom(User $me, ChurchUnit $from): void
    {
        if ($from->church_id !== $me->church_id || ! in_array($from->id, $this->places($me), true)) {
            throw new MessagingException('You may not send messages for that place.');
        }
    }

    /** @return array{places: list<string>, groups: list<string>, departments: list<string>, members: list<string>, stages: list<string>, gender: ?string} */
    private function cleanAudience(User $me, array $a): array
    {
        $num = fn ($v, int $lo, int $hi) => is_numeric($v) && (int) $v >= $lo && (int) $v <= $hi ? (int) $v : null;
        // Only ids of this church's own records count; anything else is dropped.
        $mine = function (string $key, string $model) use ($a, $me) {
            $list = array_values(array_unique(array_filter((array) ($a[$key] ?? []), fn ($v) => is_string($v) && Str::isUuid($v))));

            return $list === [] ? [] : $model::query()->where('church_id', $me->church_id)->whereIn('id', $list)->orderBy('id')->pluck('id')->all();
        };

        return [
            'places' => $mine('places', ChurchUnit::class),
            'groups' => $mine('groups', ChurchGroup::class),
            'departments' => $mine('departments', Department::class),
            'members' => $mine('members', Member::class),
            'stages' => $mine('stages', JourneyStage::class),
            'gender' => in_array($a['gender'] ?? null, ['female', 'male'], true) ? $a['gender'] : null,
            'age_min' => $num($a['age_min'] ?? null, 0, 120),
            'age_max' => $num($a['age_max'] ?? null, 0, 120),
            'absent_weeks' => $num($a['absent_weeks'] ?? null, 1, 104),
        ];
    }

    /** The newest "messages" consent per member: true, false, or missing (never asked). @return array<string, bool> */
    private function consents(array $memberIds): array
    {
        $out = [];
        foreach (array_chunk($memberIds, 1000) as $chunk) {
            $rows = DB::select('select distinct on (member_id) member_id, granted from member_consents where purpose = ? and member_id in ('
                .implode(',', array_fill(0, count($chunk), '?')).') order by member_id, recorded_at desc, id desc', ['messages', ...$chunk]);
            foreach ($rows as $row) {
                $out[$row->member_id] = (bool) $row->granted;
            }
        }

        return $out;
    }

    private static function email(?string $address): ?string
    {
        $address = mb_strtolower(trim((string) $address));

        return filter_var($address, FILTER_VALIDATE_EMAIL) ? $address : null;
    }

    private function memberWith(string $churchId, string $channel, string $address): ?Member
    {
        $found = Member::query()->where('church_id', $churchId)->where('status', '!=', 'erased')
            ->when($channel === 'email', fn ($q) => $q->whereRaw('lower(email) = ?', [$address]))
            ->when($channel === 'sms', fn ($q) => $q->whereRaw("regexp_replace(coalesce(phone, ''), '[^0-9]', '', 'g') like ?", ['%'.substr($address, -9)]))
            ->limit(2)->get();

        return $found->count() === 1 ? $found->first() : null;
    }
}
