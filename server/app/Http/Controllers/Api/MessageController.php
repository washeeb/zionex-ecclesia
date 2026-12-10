<?php

namespace App\Http\Controllers\Api;

use App\Domain\Messages\Messaging;
use App\Domain\Messages\Phone;
use App\Domain\Messages\Reminders;
use App\Domain\Messages\SmsText;
use App\Models\ChurchGroup;
use App\Models\ChurchUnit;
use App\Models\Department;
use App\Models\JourneyStage;
use App\Models\Member;
use App\Models\Message;
use App\Models\MessageOptOut;
use App\Models\MessageRecipient;
use App\Models\MessageReminder;
use App\Models\MessageSetting;
use App\Models\MessageTemplate;
use App\Security\Authorizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Messages to members (part 6a): writing and sending, what became of each, saved wordings, the stop list, settings. */
final class MessageController
{
    use Concerns;

    public function index(Request $request, Messaging $messaging): JsonResponse
    {
        $me = $this->me($request);
        abort_unless(app(Authorizer::class)->holdsAnywhere($me, 'messages.send'), 403, 'You may not see messages.');
        $f = $request->validate(['when' => 'nullable|in:sent,scheduled', 'channel' => 'nullable|in:sms,email', 'q' => 'nullable|string|max:100',
            'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:200']);
        $units = app(Authorizer::class)->reach($me, 'messages.send');
        $scheduled = ($f['when'] ?? 'sent') === 'scheduled';
        $query = Message::query()->where('church_id', $me->church_id)->where(fn ($w) => $w->where('created_by', $me->id)->orWhereIn('unit_id', $units))
            ->when($scheduled, fn ($q) => $q->where('status', 'scheduled'), fn ($q) => $q->where('status', '!=', 'scheduled'))
            ->when($f['channel'] ?? null, fn ($q, $v) => $q->where('channel', $v))
            ->when($f['q'] ?? null, function ($q, $v) {
                $like = '%'.addcslashes($v, '%_\\').'%';
                $q->where(fn ($w) => $w->whereRaw('body ilike ?', [$like])->orWhereRaw('subject ilike ?', [$like])->orWhereRaw('audience_label ilike ?', [$like]));
            });
        $total = (clone $query)->count();
        $per = $f['per_page'] ?? 50;
        $page = $f['page'] ?? 1;
        $rows = $query->with('creator:id,name')->withCount([
            'recipients as to_send' => fn ($r) => $r->where('status', '!=', 'skipped'),
            'recipients as delivered' => fn ($r) => $r->where('status', 'delivered'),
            'recipients as failed' => fn ($r) => $r->where('status', 'failed'),
        ])->orderBy('send_at', $scheduled ? 'asc' : 'desc')->offset(($page - 1) * $per)->limit($per)->get();

        return response()->json(['rows' => $rows->map(fn (Message $m) => self::row($m) + ['to_send' => $m->to_send, 'delivered' => $m->delivered, 'failed' => $m->failed]),
            'total' => $total, 'page' => $page, 'per_page' => $per, 'can_send' => $messaging->places($me) !== []]);
    }

    /** What the message form offers. */
    public function options(Request $request, Messaging $messaging): JsonResponse
    {
        $me = $this->me($request);
        $places = $messaging->places($me);
        abort_if($places === [], 403, 'You may not send messages.');
        $units = ChurchUnit::query()->where('church_id', $me->church_id)->where('is_active', true)->whereIn('id', $places)
            ->orderByRaw("case level when 'head_office' then 0 when 'area' then 1 when 'district' then 2 else 3 end")->orderBy('name')->get();
        $settings = $messaging->settings($me->church_id);

        return response()->json([
            'places' => $units->map(fn (ChurchUnit $u) => ['id' => $u->id, 'name' => $u->name, 'level' => $u->level]),
            'groups' => ChurchGroup::query()->where('church_id', $me->church_id)->where('is_active', true)->whereIn('unit_id', $places)->with('unit:id,name')
                ->orderBy('name')->get()->map(fn (ChurchGroup $g) => ['id' => $g->id, 'name' => $g->name, 'unit' => $g->unit?->name]),
            'departments' => Department::query()->where('church_id', $me->church_id)->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'stages' => JourneyStage::query()->where('church_id', $me->church_id)->where('is_active', true)->orderBy('position')->get(['id', 'name']),
            'templates' => MessageTemplate::query()->where('church_id', $me->church_id)->where('is_active', true)->orderBy('name')
                ->get(['id', 'name', 'channel', 'subject', 'body']),
            'placeholders' => Messaging::PLACEHOLDERS,
            'sms' => ['ready' => $settings->smsReady(), 'provider' => MessageSetting::PROVIDERS[$settings->sms_provider] ?? null, 'sender' => $settings->sms_sender,
                'max' => Messaging::SMS_MAX],
            'email' => ['ready' => Messaging::emailReady(), 'max' => Messaging::EMAIL_MAX],
            'skipped' => MessageRecipient::SKIPPED,
            'can_set_up' => $messaging->mayRun($me),
        ]);
    }

    /** People to pick one by one: members the person may message. */
    public function people(Request $request, Messaging $messaging): JsonResponse
    {
        $me = $this->me($request);
        $q = trim((string) $request->validate(['q' => 'required|string|min:2|max:100'])['q']);
        $query = $messaging->reachable($me)->where('members.status', 'active');
        MemberController::searchWords($query, $q);

        return response()->json(['rows' => $query->with('unit:id,name')->orderBy('last_name')->orderBy('first_name')->limit(20)->get()
            ->map(fn (Member $m) => ['id' => $m->id, 'name' => "{$m->first_name} {$m->last_name}", 'number' => $m->reference(), 'unit' => $m->unit?->name,
                'phone' => (bool) $m->phone, 'email' => (bool) $m->email])]);
    }

    public function preview(Request $request, Messaging $messaging): JsonResponse
    {
        $me = $this->me($request);
        $d = $this->messageRules($request);
        $out = $messaging->preview($me, $this->unit($request, $d['unit_id']), $d['channel'], $d['audience'] ?? [], (string) ($d['body'] ?? ''));

        return response()->json($out + ['measure' => SmsText::measure((string) ($d['body'] ?? ''))]);
    }

    public function store(Request $request, Messaging $messaging): JsonResponse
    {
        $me = $this->me($request);
        $d = $this->messageRules($request) + $request->validate(['send_at' => 'nullable|date']);
        $m = $messaging->compose($me, $this->unit($request, $d['unit_id']), $d);
        // Sent straight after the answer goes back; the scheduler (zoe:messages, every minute) sends the rest and
        // takes over anything that stalls.
        if ($m->send_at->lte(now())) {
            dispatch(fn () => app(Messaging::class)->send($m->id))->afterResponse();
        }

        return response()->json(['id' => $m->id], 201);
    }

    public function show(Request $request, Messaging $messaging, string $id): JsonResponse
    {
        $me = $this->me($request);
        $m = $this->message($request, $messaging, $id);
        $counts = $m->recipients()->selectRaw('status, count(*) as n, sum(parts) as parts')->groupBy('status')->get()->keyBy('status');
        $skipped = $m->recipients()->where('status', 'skipped')->whereNotNull('skip_reason')->selectRaw('skip_reason, count(*) as n')->groupBy('skip_reason')
            ->pluck('n', 'skip_reason');

        return response()->json(self::row($m) + [
            'body' => $m->body, 'error' => $m->error, 'cancel_reason' => $m->cancel_reason, 'finished_at' => $m->finished_at?->toIso8601String(),
            'figures' => collect(MessageRecipient::STATUSES)->keys()->mapWithKeys(fn ($s) => [$s => (int) ($counts[$s]->n ?? 0)])->all()
                + ['parts' => (int) $counts->whereIn('status', ['sent', 'delivered', 'failed'])->sum('parts')],
            'skipped' => $skipped, 'skip_labels' => MessageRecipient::SKIPPED,
            'can' => ['cancel' => in_array($m->status, ['scheduled', 'failed'], true), 'retry' => $m->status === 'failed'],
        ]);
    }

    public function recipients(Request $request, Messaging $messaging, string $id): JsonResponse
    {
        $m = $this->message($request, $messaging, $id);
        $f = $request->validate(['status' => 'nullable|in:queued,sent,delivered,failed,skipped', 'q' => 'nullable|string|max:100',
            'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:500']);
        $query = $m->recipients()->when($f['status'] ?? null, fn ($q, $v) => $q->where('message_recipients.status', $v))
            ->when(trim($f['q'] ?? '') !== '', fn ($q) => $q->whereHas('member', fn ($w) => MemberController::searchWords($w, trim($f['q']))));
        $total = (clone $query)->count();
        $per = $f['per_page'] ?? 100;
        $page = $f['page'] ?? 1;
        $rows = $query->with('member:id,church_id,first_name,last_name,number,status')->leftJoin('members', 'members.id', '=', 'message_recipients.member_id')
            ->orderBy('members.last_name')->orderBy('members.first_name')->select('message_recipients.*')->offset(($page - 1) * $per)->limit($per)->get();

        return response()->json(['rows' => $rows->map(fn (MessageRecipient $r) => ['id' => $r->id, 'member_id' => $r->member_id,
            'name' => $r->member ? "{$r->member->first_name} {$r->member->last_name}" : '', 'number' => $r->member?->reference(),
            'to' => $m->channel === 'sms' ? Phone::hint($r->address) : $r->address, 'status' => $r->status, 'skip_reason' => $r->skip_reason,
            'error' => $r->error, 'parts' => $r->parts, 'sent_at' => $r->sent_at?->toIso8601String(), 'done_at' => $r->done_at?->toIso8601String()]),
            'total' => $total, 'page' => $page, 'per_page' => $per]);
    }

    public function cancel(Request $request, Messaging $messaging, string $id): JsonResponse
    {
        $m = $messaging->cancel($this->me($request), $this->message($request, $messaging, $id), (string) $request->validate(['reason' => 'required|string|max:255'])['reason']);

        return response()->json(self::row($m));
    }

    public function retry(Request $request, Messaging $messaging, string $id): JsonResponse
    {
        $m = $messaging->retry($this->me($request), $this->message($request, $messaging, $id));
        dispatch(fn () => app(Messaging::class)->send($m->id))->afterResponse();

        return response()->json(self::row($m));
    }

    // ---- Settings --------------------------------------------------------------------------------------------------

    public function settings(Request $request, Messaging $messaging): JsonResponse
    {
        $me = $this->me($request);
        abort_unless($messaging->mayRun($me), 403, 'You may not change the message settings.');

        return response()->json(self::settingsRow($messaging->settings($me->church_id)));
    }

    public function saveSettings(Request $request, Messaging $messaging): JsonResponse
    {
        $d = $request->validate(['sms_provider' => 'nullable|string|max:12', 'sms_sender' => 'nullable|string|max:40', 'keys' => 'nullable|array',
            'keys.*' => 'nullable|string|max:200', 'country_code' => 'required|string|max:4', 'audience_rule' => 'required|string|max:12']);

        return response()->json(self::settingsRow($messaging->saveSettings($this->me($request), $d)));
    }

    public function testSms(Request $request, Messaging $messaging): JsonResponse
    {
        $number = (string) $request->validate(['number' => 'required|string|max:30'])['number'];

        return response()->json(['result' => $messaging->testSms($this->me($request), $number)]);
    }

    public function balance(Request $request, Messaging $messaging): JsonResponse
    {
        $balance = $messaging->balance($this->me($request));

        return response()->json(['balance' => $balance ?? 'This provider does not say the balance to other programs. Check it on their website.']);
    }

    // ---- Automatic reminders (part 6b) ----------------------------------------------------------------------------------

    public function reminders(Request $request, Messaging $messaging, Reminders $reminders): JsonResponse
    {
        $me = $this->me($request);
        abort_unless($messaging->mayRun($me), 403, 'You may not change the reminders.');

        return response()->json(['rows' => collect($reminders->all($me->church_id))->map(fn (MessageReminder $r, string $kind) => [
            'kind' => $kind, 'name' => MessageReminder::KINDS[$kind][0], 'about' => MessageReminder::KINDS[$kind][1], 'is_on' => $r->is_on,
            'channel' => $r->channel, 'days_before' => $r->days_before, 'send_time' => $r->send_time, 'body' => $r->body,
            'last_run_on' => $r->last_run_on?->toDateString()])->values(),
            'marks' => ['rota' => ['{rota}', '{date}'], 'event' => ['{event}', '{date}'], 'birthday' => []]]);
    }

    public function saveReminder(Request $request, Reminders $reminders, string $kind): JsonResponse
    {
        $d = $request->validate(['is_on' => 'required|boolean', 'channel' => 'required|in:sms,email', 'days_before' => 'nullable|integer|min:0|max:14',
            'send_time' => 'required|string|max:5', 'body' => 'required|string|max:1000']);
        $reminders->save($this->me($request), $kind, $d);

        return response()->json(['ok' => true]);
    }

    // ---- Saved wordings ------------------------------------------------------------------------------------------------

    public function templates(Request $request): JsonResponse
    {
        $me = $this->me($request);
        abort_unless(app(Authorizer::class)->holdsAnywhere($me, 'messages.send'), 403, 'You may not see messages.');
        $all = $request->boolean('all');

        return response()->json(['rows' => MessageTemplate::query()->where('church_id', $me->church_id)->when(! $all, fn ($q) => $q->where('is_active', true))
            ->orderBy('name')->get(['id', 'name', 'channel', 'subject', 'body', 'is_active']), 'placeholders' => Messaging::PLACEHOLDERS]);
    }

    public function saveTemplate(Request $request, Messaging $messaging, ?string $id = null): JsonResponse
    {
        $me = $this->me($request);
        $d = $request->validate(['name' => 'required|string|max:100', 'channel' => 'required|in:sms,email', 'subject' => 'nullable|string|max:150',
            'body' => 'required|string|max:20000', 'is_active' => 'nullable|boolean']);
        $t = $id ? MessageTemplate::query()->where('church_id', $me->church_id)->findOrFail($id) : null;
        $t = $messaging->saveTemplate($me, $t, $d);

        return response()->json(['id' => $t->id], $id ? 200 : 201);
    }

    // ---- The stop list ---------------------------------------------------------------------------------------------------

    public function stopped(Request $request, Messaging $messaging): JsonResponse
    {
        $me = $this->me($request);
        abort_unless(app(Authorizer::class)->holdsAnywhere($me, 'messages.send'), 403, 'You may not see messages.');
        $f = $request->validate(['q' => 'nullable|string|max:100', 'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:200']);
        $query = MessageOptOut::query()->where('message_opt_outs.church_id', $me->church_id)
            ->when(trim($f['q'] ?? '') !== '', function ($q) use ($f) {
                $v = trim($f['q']);
                $digits = preg_replace('/\D/', '', $v);
                $q->where(fn ($w) => $w->whereRaw('address ilike ?', ['%'.addcslashes($v, '%_\\').'%'])
                    ->when(strlen($digits) >= 4, fn ($x) => $x->orWhere('address', 'like', '%'.substr($digits, -9).'%'))
                    ->orWhereHas('member', fn ($m) => MemberController::searchWords($m, $v)));
            });
        $total = (clone $query)->count();
        $per = $f['per_page'] ?? 50;
        $page = $f['page'] ?? 1;

        return response()->json(['rows' => $query->with('member:id,church_id,first_name,last_name,number', 'recorder:id,name')->orderByDesc('created_at')
            ->offset(($page - 1) * $per)->limit($per)->get()->map(fn (MessageOptOut $o) => ['id' => $o->id, 'channel' => $o->channel,
                'address' => $o->channel === 'sms' ? '+'.$o->address : $o->address, 'member' => $o->member ? "{$o->member->first_name} {$o->member->last_name}" : null,
                'member_id' => $o->member_id, 'how' => $o->how, 'note' => $o->note, 'by' => $o->recorder?->name, 'at' => $o->created_at?->toIso8601String()]),
            'total' => $total, 'page' => $page, 'per_page' => $per, 'can_remove' => $messaging->mayRun($me)]);
    }

    public function stop(Request $request, Messaging $messaging): JsonResponse
    {
        $d = $request->validate(['channel' => 'required|in:sms,email', 'address' => 'required|string|max:150', 'note' => 'nullable|string|max:255']);
        $o = $messaging->stop($this->me($request), $d['channel'], $d['address'], $d['note'] ?? null);

        return response()->json(['id' => $o->id], 201);
    }

    public function unstop(Request $request, Messaging $messaging, string $id): JsonResponse
    {
        $me = $this->me($request);
        $o = MessageOptOut::query()->where('church_id', $me->church_id)->findOrFail($id);
        $messaging->unstop($me, $o, (string) $request->validate(['reason' => 'required|string|max:255'])['reason']);

        return response()->json(['ok' => true]);
    }

    // ---- Helpers -------------------------------------------------------------------------------------------------------

    private function message(Request $request, Messaging $messaging, string $id): Message
    {
        $me = $this->me($request);
        $m = Message::query()->where('church_id', $me->church_id)->with('creator:id,name', 'unit:id,name')->findOrFail($id);
        abort_unless($messaging->maySee($me, $m), 403, 'You may not see this message.');

        return $m;
    }

    /** @return array<string, mixed> */
    private function messageRules(Request $request): array
    {
        return $request->validate(['unit_id' => 'required|uuid', 'channel' => 'required|in:sms,email', 'subject' => 'nullable|string|max:150',
            'body' => 'nullable|string|max:20000', 'audience' => 'nullable|array', 'audience.places' => 'nullable|array', 'audience.groups' => 'nullable|array',
            'audience.departments' => 'nullable|array', 'audience.members' => 'nullable|array', 'audience.stages' => 'nullable|array',
            'audience.gender' => 'nullable|in:female,male', 'audience.age_min' => 'nullable|integer|min:0|max:120',
            'audience.age_max' => 'nullable|integer|min:0|max:120', 'audience.absent_weeks' => 'nullable|integer|min:1|max:104']);
    }

    /** @return array<string, mixed> */
    private static function row(Message $m): array
    {
        return ['id' => $m->id, 'channel' => $m->channel, 'subject' => $m->subject, 'preview' => mb_substr($m->body, 0, 120), 'audience' => $m->audience_label,
            'status' => $m->status, 'send_at' => $m->send_at->toIso8601String(),
            'by' => $m->creator?->name ?? ($m->made_by !== 'person' ? 'Automatic reminder' : null), 'unit_id' => $m->unit_id, 'made_by' => $m->made_by];
    }

    /** The settings, with the keys shown only as their last four characters. */
    private static function settingsRow(MessageSetting $s): array
    {
        $keys = [];
        foreach (MessageSetting::KEYS as $provider => $fields) {
            foreach ($fields as $key => $label) {
                $value = $s->sms_provider === $provider ? (string) ($s->credentials[$key] ?? '') : '';
                $keys[$provider][$key] = ['label' => $label, 'saved' => $value !== '' ? '…'.mb_substr($value, -4) : null];
            }
        }

        return ['sms_provider' => $s->sms_provider, 'sms_sender' => $s->sms_sender, 'country_code' => $s->country_code, 'audience_rule' => $s->audience_rule,
            'ready' => $s->smsReady(), 'providers' => MessageSetting::PROVIDERS, 'keys' => $keys, 'audience_rules' => MessageSetting::AUDIENCE_RULES,
            'email_ready' => Messaging::emailReady(), 'mail_from' => config('mail.from.address')];
    }
}
