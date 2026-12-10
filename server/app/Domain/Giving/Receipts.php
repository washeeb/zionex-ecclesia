<?php

namespace App\Domain\Giving;

use App\Domain\Messages\Gateways\Gateways;
use App\Domain\Messages\Messaging;
use App\Domain\Messages\MessagingException;
use App\Models\Church;
use App\Models\ChurchUnit;
use App\Models\EventRegistration;
use App\Models\FinanceSetting;
use App\Models\Gift;
use App\Models\Member;
use App\Models\OnlinePayment;
use App\Models\ReceiptSend;
use App\Models\User;
use App\Security\Authorizer;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;
use ZionEX\Platform\Audit\Actor;
use ZionEX\Platform\Audit\AuditLog;
use ZionEX\Platform\Audit\Recorder;

/**
 * Receipts and giving statements by SMS or e-mail (part 7d).
 *  - By itself, when the church switches it on: each named gift's receipt, and a ticket paid online.
 *  - By hand: a gift's receipt (giving.record at its place), a member's statement for a year, or the statements of
 *    everyone who gave in a year at the places the person records giving for.
 * Sends wait in a queue the scheduler works through (zoe:receipts), through the church's SMS provider (part 6a) and
 * the server's e-mail. A member who said no to messages, and addresses on the stop list, get none.
 */
final class Receipts
{
    private const STALE_MINUTES = 15;

    public function __construct(private readonly Recorder $recorder, private readonly Authorizer $authz, private readonly Messaging $messaging,
        private readonly Gateways $gateways) {}

    public function settings(string $churchId): FinanceSetting
    {
        return FinanceSetting::query()->find($churchId) ?? new FinanceSetting(['church_id' => $churchId]);
    }

    public function saveSettings(User $by, bool $sms, bool $email): FinanceSetting
    {
        if (! $this->authz->allows($by, 'finance.manage')) {
            throw new GivingException('Only those who keep the accounts church-wide may change how receipts are sent.');
        }
        if ($sms && ! $this->messaging->settings($by->church_id)->smsReady()) {
            throw new GivingException('Set up an SMS provider first (Messages → Message settings).');
        }
        $s = $this->settings($by->church_id)->fill(['receipt_sms' => $sms, 'receipt_email' => $email]);

        return $this->recorder->transaction(fn () => $this->recorder->save($by->actor(), $s, 'receipts.settings_changed'));
    }

    // ---- By itself ------------------------------------------------------------------------------------------------------

    /** Called inside the transaction that records a named gift. */
    public function afterGift(Gift $gift, ?OnlinePayment $paid = null): void
    {
        if (! $gift->receipt_no || $gift->amount_minor <= 0) {
            return;
        }
        $s = $this->settings($gift->church_id);
        foreach (['sms' => $s->receipt_sms, 'email' => $s->receipt_email] as $channel => $on) {
            if (! $on) {
                continue;
            }
            $raw = $gift->member_id ? $gift->member?->{$channel === 'sms' ? 'phone' : 'email'} : $paid?->{$channel === 'sms' ? 'phone' : 'email'};
            $address = $this->messaging->address($gift->church_id, $channel, $raw);
            if ($address !== null && $this->messaging->receiptBlocked($gift->church_id, $channel, $address, $gift->member_id) === null) {
                $this->queue(Actor::system($gift->church_id, 'Receipts', 'queue'), ['church_id' => $gift->church_id, 'kind' => 'gift', 'gift_id' => $gift->id,
                    'channel' => $channel, 'address' => $address], 'receipt.queued');
            }
        }
    }

    /** Called inside the transaction that marks a ticket paid online. */
    public function afterTicket(EventRegistration $r): void
    {
        if (! $r->receipt_no) {
            return;
        }
        $s = $this->settings($r->church_id);
        foreach (['sms' => $s->receipt_sms, 'email' => $s->receipt_email] as $channel => $on) {
            $raw = $channel === 'sms' ? ($r->phone ?: $r->member?->phone) : ($r->email ?: $r->member?->email);
            $address = $on ? $this->messaging->address($r->church_id, $channel, $raw) : null;
            if ($address !== null && $this->messaging->receiptBlocked($r->church_id, $channel, $address, $r->member_id) === null) {
                $this->queue(Actor::system($r->church_id, 'Receipts', 'queue'), ['church_id' => $r->church_id, 'kind' => 'ticket', 'registration_id' => $r->id,
                    'channel' => $channel, 'address' => $address], 'receipt.queued');
            }
        }
    }

    // ---- By hand --------------------------------------------------------------------------------------------------------

    /** A gift's receipt, to the giver's number or address on record, or to one typed in. */
    public function sendGift(User $by, Gift $gift, string $channel, ?string $to = null): ReceiptSend
    {
        if (! in_array($gift->unit_id, $this->authz->reach($by, 'giving.record'), true)) {
            throw new GivingException('You may not send receipts for this place.');
        }
        if (! $gift->receipt_no || $gift->amount_minor <= 0) {
            throw new GivingException('Only a named gift has a receipt to send.');
        }
        $this->mustChannel($by->church_id, $channel);
        $paid = OnlinePayment::query()->where('gift_id', $gift->id)->first();
        $raw = filled($to) ? $to : ($gift->member_id ? $gift->member?->{$channel === 'sms' ? 'phone' : 'email'} : $paid?->{$channel === 'sms' ? 'phone' : 'email'});
        $address = $this->mustReach($by->church_id, $channel, $raw, $gift->member_id);

        return $this->queue($by->actor(), ['church_id' => $by->church_id, 'kind' => 'gift', 'gift_id' => $gift->id, 'channel' => $channel, 'address' => $address,
            'asked_by' => $by->id], 'receipt.asked');
    }

    /** One member's giving statement for a year. */
    public function sendStatement(User $by, Member $member, int $year, string $channel): ReceiptSend
    {
        if ($member->church_id !== $by->church_id || ! in_array($member->unit_id, $this->authz->reach($by, 'giving.record'), true)) {
            throw new GivingException('You may not send this member\'s statement.');
        }
        $this->mustYear($year);
        $this->mustChannel($by->church_id, $channel);
        if (! Gift::query()->where('member_id', $member->id)->whereYear('given_on', $year)->exists()) {
            throw new GivingException("No giving is recorded for this member in {$year}.");
        }
        $address = $this->mustReach($by->church_id, $channel, $channel === 'sms' ? $member->phone : $member->email, $member->id);

        return $this->queue($by->actor(), ['church_id' => $by->church_id, 'kind' => 'statement', 'member_id' => $member->id, 'year' => $year, 'channel' => $channel,
            'address' => $address, 'asked_by' => $by->id], 'statement.asked');
    }

    /**
     * The statements of every member who gave in a year, at the places the person records giving for (or one place and
     * those under it). @return array{queued: int, skipped: array<string, int>}
     */
    public function sendStatements(User $by, int $year, string $channel, ?ChurchUnit $under = null): array
    {
        $this->mustYear($year);
        $this->mustChannel($by->church_id, $channel);
        $units = $this->authz->reach($by, 'giving.record');
        if ($under) {
            $below = ChurchUnit::query()->where('church_id', $by->church_id)->get(['id', 'parent_id'])->groupBy('parent_id');
            $keep = [$under->id];
            for ($i = 0; $i < count($keep); $i++) {
                foreach ($below[$keep[$i]] ?? [] as $u) {
                    $keep[] = $u->id;
                }
            }
            $units = array_values(array_intersect($units, $keep));
        }
        if ($units === []) {
            throw new GivingException('You may not send statements for this place.');
        }
        $members = Member::query()->where('church_id', $by->church_id)->whereIn('unit_id', $units)
            ->whereIn('id', Gift::query()->select('member_id')->whereNotNull('member_id')->whereYear('given_on', $year)->groupBy('member_id')
                ->havingRaw('sum(amount_minor) > 0'))
            ->get(['id', 'phone', 'email']);
        $rows = [];
        $skipped = [];
        $seen = [];
        foreach ($members as $m) {
            $address = $this->messaging->address($by->church_id, $channel, $channel === 'sms' ? $m->phone : $m->email);
            $why = $this->messaging->receiptBlocked($by->church_id, $channel, $address, $m->id)
                ?? (isset($seen[$address]) ? 'same_address' : null);
            if ($why !== null) {
                $skipped[$why] = ($skipped[$why] ?? 0) + 1;

                continue;
            }
            $seen[$address] = true;
            $rows[] = ['id' => (string) Str::uuid7(), 'church_id' => $by->church_id, 'kind' => 'statement', 'member_id' => $m->id, 'year' => $year,
                'channel' => $channel, 'address' => $address, 'status' => 'queued', 'asked_by' => $by->id, 'version' => 1, 'created_at' => now(), 'updated_at' => now()];
        }
        if ($rows === []) {
            throw new GivingException('Nobody who gave in '.$year.' can get a statement this way'.($skipped ? ' (no '.($channel === 'sms' ? 'number' : 'e-mail address')
                .', said no to messages, or on the stop list).' : '.'));
        }
        DB::transaction(function () use ($rows, $by, $year, $channel, $skipped) {
            foreach (array_chunk($rows, 500) as $chunk) {
                ReceiptSend::query()->insert($chunk);
            }
            app(AuditLog::class)->recordRef($by->actor(), 'statements.asked', 'receipt_sends', null, ['year' => [null, $year], 'channel' => [null, $channel],
                'queued' => [null, count($rows)], 'skipped' => [null, array_sum($skipped)]]);
        });

        return ['queued' => count($rows), 'skipped' => $skipped];
    }

    // ---- Sending ----------------------------------------------------------------------------------------------------------

    /** Sends what is waiting. @return int how many were sent */
    public function sendDue(int $max = 200): int
    {
        // A run that stopped part-way (the server restarted) leaves its sends to be tried again by hand.
        ReceiptSend::query()->where('status', 'sending')->where('updated_at', '<', now()->subMinutes(self::STALE_MINUTES))
            ->update(['status' => 'failed', 'note' => 'Stopped part-way. Send it again.', 'updated_at' => now()]);
        $ids = ReceiptSend::query()->where('status', 'queued')->orderBy('created_at')->limit($max)->pluck('id');
        if ($ids->isEmpty() || ReceiptSend::query()->whereIn('id', $ids)->where('status', 'queued')->update(['status' => 'sending', 'updated_at' => now()]) === 0) {
            return 0;
        }
        $sent = 0;
        $rows = ReceiptSend::query()->whereIn('id', $ids)->where('status', 'sending')->with('gift.fund', 'gift.member', 'registration.event', 'registration.ticket',
            'registration.member', 'member')->get();
        foreach ($rows->groupBy(fn (ReceiptSend $r) => $r->church_id.'|'.$r->channel) as $group) {
            $sent += $group->first()->channel === 'sms' ? $this->sendSms($group) : $this->sendEmails($group);
        }

        return $sent;
    }

    /** @param Collection<int, ReceiptSend> $group */
    private function sendSms($group): int
    {
        $churchId = $group->first()->church_id;
        $settings = $this->messaging->settings($churchId);
        if (! $settings->smsReady()) {
            ReceiptSend::query()->whereIn('id', $group->pluck('id'))->update(['status' => 'failed', 'note' => 'No SMS provider is set up.', 'updated_at' => now()]);

            return 0;
        }
        $church = Church::query()->findOrFail($churchId);
        $sent = 0;
        foreach ($group->chunk(100) as $chunk) {
            $chunk = $chunk->values();
            try {
                $results = $this->gateways->for($settings)->send($settings->sms_sender, $chunk->map(fn (ReceiptSend $r) => ['to' => $r->address,
                    'text' => Str::limit($this->text($r, $church, 'sms')['body'], Messaging::SMS_MAX, '…')])->all());
            } catch (MessagingException $e) {
                $results = array_fill(0, $chunk->count(), ['ok' => false, 'ref' => null, 'error' => $e->getMessage()]);
            }
            foreach ($chunk as $i => $r) {
                $res = $results[$i] ?? ['ok' => false, 'ref' => null, 'error' => 'No answer from the provider.'];
                $r->forceFill($res['ok'] ? ['status' => 'sent', 'provider_ref' => $res['ref'], 'sent_at' => now(), 'note' => null]
                    : ['status' => 'failed', 'note' => mb_substr((string) $res['error'], 0, 255)])->saveQuietly();
                $sent += $res['ok'] ? 1 : 0;
            }
        }

        return $sent;
    }

    /** @param Collection<int, ReceiptSend> $group */
    private function sendEmails($group): int
    {
        $church = Church::query()->findOrFail($group->first()->church_id);
        $sent = 0;
        foreach ($group as $r) {
            $t = $this->text($r, $church, 'email');
            try {
                Mail::raw($t['body']."\n\n--\n{$church->name}", function ($mail) use ($r, $t, $church) {
                    $mail->to($r->address)->subject($t['subject'])->from((string) config('mail.from.address'), $church->name);
                    if ($church->email) {
                        $mail->replyTo($church->email, $church->name);
                    }
                });
                $r->forceFill(['status' => 'sent', 'sent_at' => now(), 'note' => null])->saveQuietly();
                $sent++;
            } catch (Throwable $e) {
                report($e);
                $r->forceFill(['status' => 'failed', 'note' => 'The e-mail server refused: '.Str::limit($e->getMessage(), 200)])->saveQuietly();
            }
        }

        return $sent;
    }

    /** @return array{subject: string, body: string} */
    public function text(ReceiptSend $r, Church $church, string $channel): array
    {
        $money = fn (int $minor, string $cur) => $cur.' '.number_format($minor / 100, 2);
        $day = fn ($d) => $d->format('j M Y');
        if ($r->kind === 'gift') {
            $g = $r->gift;
            $who = $g->member?->first_name ?? $g->giver_name ?? '';
            $amount = $money($g->amount_minor, $g->currency);

            return $channel === 'sms'
                ? ['subject' => '', 'body' => "{$church->name}: Thank you, {$who}. We received {$amount} for {$g->fund->name} on {$day($g->given_on)}. Receipt {$g->receipt_no}."]
                : ['subject' => "Receipt {$g->receipt_no} from {$church->name}", 'body' => "Dear {$g->giverName()},\n\nThank you. We received your gift:\n\n"
                    ."Receipt: {$g->receipt_no}\nFor: {$g->fund->name}\nAmount: {$amount}\nDate: {$day($g->given_on)}\n"
                    .($g->reference ? "Reference: {$g->reference}\n" : '')."\nGod bless you."];
        }
        if ($r->kind === 'ticket') {
            $x = $r->registration;
            $amount = $money($x->amount_minor, (string) ($church->currency ?: 'GHS'));
            $what = ($x->event?->title ?? 'Event').' ('.($x->ticket?->name ?? 'Ticket').' × '.$x->seats.')';

            return $channel === 'sms'
                ? ['subject' => '', 'body' => "{$church->name}: Paid {$amount} for {$what}. Receipt {$x->receipt_no}. Thank you."]
                : ['subject' => "Receipt {$x->receipt_no} from {$church->name}", 'body' => "Dear {$x->personName()},\n\nThank you. Your payment is received:\n\n"
                    ."Receipt: {$x->receipt_no}\nFor: {$what}\nAmount: {$amount}\n\nPlease bring this receipt or your name to the desk."];
        }
        $m = $r->member;
        $gifts = Gift::query()->where('member_id', $m->id)->whereYear('given_on', $r->year)->with('fund:id,name')->orderBy('given_on')->orderBy('created_at')->get();
        $cur = (string) ($gifts->first()?->currency ?? $church->currency ?? 'GHS');
        $funds = $gifts->groupBy(fn (Gift $g) => $g->fund->name)->map(fn ($g) => (int) $g->sum('amount_minor'))->filter()->sortKeys();
        $total = $money((int) $gifts->sum('amount_minor'), $cur);
        if ($channel === 'sms') {
            $parts = $funds->map(fn ($v, $k) => $k.' '.$money($v, $cur))->implode(', ');

            return ['subject' => '', 'body' => "{$church->name}: Your giving in {$r->year}: {$total}".($funds->count() > 1 ? " ({$parts})" : '').'. Thank you, God bless you.'];
        }
        $lines = $gifts->map(fn (Gift $g) => $day($g->given_on).'  '.$g->fund->name.'  '.$money($g->amount_minor, $cur).($g->receipt_no ? '  '.$g->receipt_no : ''))->implode("\n");

        return ['subject' => "Your giving in {$r->year}: {$church->name}", 'body' => "Dear {$m->name()},\n\nThank you for your giving in {$r->year}.\n\n"
            .$funds->map(fn ($v, $k) => "{$k}: ".$money($v, $cur))->implode("\n")."\nTotal: {$total}\n\nEach gift:\n{$lines}\n\nGod bless you."];
    }

    // ---- Checks ---------------------------------------------------------------------------------------------------------

    private function queue(Actor $actor, array $row, string $action): ReceiptSend
    {
        return $this->recorder->transaction(fn () => $this->recorder->save($actor, new ReceiptSend($row), $action));
    }

    private function mustChannel(string $churchId, string $channel): void
    {
        if (! in_array($channel, ['sms', 'email'], true)) {
            throw new GivingException('Choose SMS or e-mail.');
        }
        if ($channel === 'sms' && ! $this->messaging->settings($churchId)->smsReady()) {
            throw new GivingException('Set up an SMS provider first (Messages → Message settings).');
        }
    }

    private function mustReach(string $churchId, string $channel, ?string $raw, ?string $memberId): string
    {
        $address = $this->messaging->address($churchId, $channel, $raw);
        $why = $this->messaging->receiptBlocked($churchId, $channel, $address, $memberId);
        if ($why !== null) {
            throw new GivingException(match ($why) {
                'no_address' => $channel === 'sms' ? 'There is no phone number to send it to. Type one in.' : 'There is no e-mail address to send it to. Type one in.',
                'refused' => 'This member said no to messages.',
                default => 'This '.($channel === 'sms' ? 'number' : 'address').' is on the stop list.',
            });
        }

        return (string) $address;
    }

    private function mustYear(int $year): void
    {
        if ($year < 2000 || $year > (int) date('Y')) {
            throw new GivingException('Choose a year up to this one.');
        }
    }
}
