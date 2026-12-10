<?php

namespace App\Http\Controllers\Api;

use App\Domain\Giving\GivingException;
use App\Domain\Giving\Receipts;
use App\Domain\Messages\Messaging;
use App\Models\ChurchUnit;
use App\Models\Gift;
use App\Models\Member;
use App\Models\ReceiptSend;
use App\Security\Authorizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use ZionEX\Platform\Audit\Recorder;

/** Receipts and giving statements by SMS or e-mail (part 7d): the switches, sending by hand, and what was sent. */
final class ReceiptController
{
    use Concerns;

    public function settings(Request $request, Receipts $receipts, Authorizer $authz): JsonResponse
    {
        $me = $this->me($request);
        abort_unless($authz->holdsAnywhere($me, 'giving.view'), 403, 'You may not see giving.');
        $s = $receipts->settings($me->church_id);
        $sms = app(Messaging::class)->settings($me->church_id)->smsReady();

        return response()->json(['receipt_sms' => $s->receipt_sms, 'receipt_email' => $s->receipt_email, 'sms_ready' => $sms,
            'can_change' => $authz->allows($me, 'finance.manage'), 'can_send' => $authz->holdsAnywhere($me, 'giving.record'),
            'places' => ChurchUnit::query()->whereIn('id', $authz->reach($me, 'giving.record'))->orderBy('name')->get(['id', 'name'])]);
    }

    public function saveSettings(Request $request, Receipts $receipts): JsonResponse
    {
        $d = $request->validate(['receipt_sms' => 'required|boolean', 'receipt_email' => 'required|boolean']);
        $receipts->saveSettings($this->me($request), $d['receipt_sms'], $d['receipt_email']);

        return response()->json(['ok' => true]);
    }

    public function index(Request $request, Authorizer $authz): JsonResponse
    {
        $me = $this->me($request);
        $see = $authz->reach($me, 'giving.view');
        abort_if($see === [], 403, 'You may not see giving.');
        $f = $request->validate(['status' => 'nullable|in:queued,sent,failed', 'kind' => 'nullable|in:gift,ticket,statement', 'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:200', 'all' => 'nullable|boolean']);
        $query = $this->visible($me->church_id, $see)
            ->when($f['status'] ?? null, fn ($q, $v) => $v === 'queued' ? $q->whereIn('status', ['queued', 'sending']) : $q->where('status', $v))
            ->when($f['kind'] ?? null, fn ($q, $v) => $q->where('kind', $v));
        $total = (clone $query)->count();
        $per = ($f['all'] ?? false) ? 5000 : ($f['per_page'] ?? 50);
        $page = ($f['all'] ?? false) ? 1 : ($f['page'] ?? 1);
        $record = $authz->reach($me, 'giving.record');
        $rows = $query->with('gift:id,receipt_no,giver_name,member_id,unit_id', 'gift.member:id,first_name,last_name', 'registration:id,receipt_no,name,member_id',
            'registration.member:id,first_name,last_name', 'member:id,first_name,last_name,unit_id', 'asker:id,name')
            ->orderByDesc('created_at')->offset(($page - 1) * $per)->limit($per)->get();

        return response()->json(['rows' => $rows->map(fn (ReceiptSend $r) => ['id' => $r->id, 'at' => $r->created_at->toIso8601String(), 'kind' => $r->kind,
            'kind_label' => ReceiptSend::KINDS[$r->kind] ?? $r->kind,
            'what' => match ($r->kind) {
                'gift' => (string) $r->gift?->receipt_no, 'ticket' => (string) $r->registration?->receipt_no, default => (string) $r->year
            },
            'to' => match ($r->kind) {
                'gift' => $r->gift?->giverName(), 'ticket' => $r->registration?->personName(), default => $r->member?->name()
            },
            'channel' => $r->channel === 'sms' ? 'SMS' : 'E-mail', 'address' => self::masked((string) $r->address), 'status' => $r->status,
            'status_label' => ReceiptSend::STATUSES[$r->status] ?? $r->status, 'note' => $r->note, 'by' => $r->asker?->name ?? 'Sent by itself',
            'sent_at' => $r->sent_at?->toIso8601String(),
            'can_retry' => $r->status === 'failed' && in_array($r->gift?->unit_id ?? $r->member?->unit_id ?? '', $record, true)]),
            'total' => $total, 'page' => $page, 'per_page' => $per]);
    }

    public function sendGift(Request $request, Receipts $receipts, string $id): JsonResponse
    {
        $me = $this->me($request);
        $d = $request->validate(['channel' => 'required|in:sms,email', 'to' => 'nullable|string|max:150']);
        $gift = Gift::query()->where('church_id', $me->church_id)->with('member')->findOrFail($id);
        $receipts->sendGift($me, $gift, $d['channel'], $d['to'] ?? null);

        return response()->json(['ok' => true]);
    }

    public function sendStatement(Request $request, Receipts $receipts, string $member): JsonResponse
    {
        $me = $this->me($request);
        $d = $request->validate(['channel' => 'required|in:sms,email', 'year' => 'required|integer']);
        $receipts->sendStatement($me, Member::query()->where('church_id', $me->church_id)->findOrFail($member), (int) $d['year'], $d['channel']);

        return response()->json(['ok' => true]);
    }

    public function sendStatements(Request $request, Receipts $receipts): JsonResponse
    {
        $me = $this->me($request);
        $d = $request->validate(['channel' => 'required|in:sms,email', 'year' => 'required|integer', 'unit_id' => 'nullable|uuid']);
        $under = filled($d['unit_id'] ?? null) ? ChurchUnit::query()->where('church_id', $me->church_id)->findOrFail($d['unit_id']) : null;

        return response()->json($receipts->sendStatements($me, (int) $d['year'], $d['channel'], $under));
    }

    /** A send that failed, tried again (after the provider's credit is topped up, say). */
    public function again(Request $request, Authorizer $authz, string $id): JsonResponse
    {
        $me = $this->me($request);
        $r = ReceiptSend::query()->where('church_id', $me->church_id)->with('gift', 'member')->findOrFail($id);
        if ($r->status !== 'failed' || ! in_array($r->gift?->unit_id ?? $r->member?->unit_id ?? '', $authz->reach($me, 'giving.record'), true)) {
            throw new GivingException('Only a send that failed, for a place you record giving for, can be tried again.');
        }
        $r->fill(['status' => 'queued', 'note' => null]);
        app(Recorder::class)->transaction(fn () => app(Recorder::class)->save($me->actor(), $r, 'receipt.retried'));

        return response()->json(['ok' => true]);
    }

    /** Sends about gifts and statements at the places seen, and ticket receipts of events there. */
    private function visible(string $churchId, array $units): Builder
    {
        return ReceiptSend::query()->where('church_id', $churchId)->where(fn ($q) => $q
            ->whereHas('gift', fn ($g) => $g->whereIn('unit_id', $units))
            ->orWhereHas('member', fn ($m) => $m->whereIn('unit_id', $units))
            ->orWhereHas('registration.event', fn ($e) => $e->whereIn('unit_id', $units)));
    }

    /** Enough of a number or address to know it, not enough to copy it. */
    private static function masked(string $a): string
    {
        if (str_contains($a, '@')) {
            [$user, $host] = explode('@', $a, 2);

            return mb_substr($user, 0, 2).'…@'.$host;
        }

        return strlen($a) > 4 ? str_repeat('•', 3).substr($a, -4) : $a;
    }
}
