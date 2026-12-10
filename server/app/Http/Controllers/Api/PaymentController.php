<?php

namespace App\Http\Controllers\Api;

use App\Domain\Payments\OnlinePayments;
use App\Models\OnlinePayment;
use App\Models\PaymentSetting;
use App\Security\Authorizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Payment settings and the list of online payments (part 7c). Keys are never sent back: only whether each is saved. */
final class PaymentController
{
    use Concerns;

    public function settings(Request $request, OnlinePayments $payments, Authorizer $authz): JsonResponse
    {
        $me = $this->me($request);
        abort_unless($authz->allows($me, 'finance.manage'), 403, 'Only those who keep the accounts church-wide see the payment settings.');
        $s = $payments->settings($me->church_id);
        $c = (array) ($s->credentials ?? []);

        return response()->json([
            'provider' => $s->provider, 'giving_open' => $s->giving_open, 'events_open' => $s->events_open, 'ready' => $s->ready(),
            'providers' => PaymentSetting::PROVIDERS, 'keys' => PaymentSetting::KEYS,
            'saved' => collect(PaymentSetting::KEYS[$s->provider] ?? [])->keys()->mapWithKeys(fn ($k) => [$k => filled($c[$k] ?? null)]),
            'plain' => collect($c)->only(PaymentSetting::PLAIN),
            'giving_page' => url('/give'), 'notice_url' => url('/payments/notice/'.($s->provider ?? 'provider')), 'https' => str_starts_with(url('/'), 'https://'),
        ]);
    }

    public function saveSettings(Request $request, OnlinePayments $payments): JsonResponse
    {
        $d = $request->validate(['provider' => 'nullable|string|max:12', 'keys' => 'present|array', 'keys.*' => 'nullable|string|max:500',
            'giving_open' => 'boolean', 'events_open' => 'boolean']);
        $payments->saveSettings($this->me($request), $d);

        return response()->json(['ok' => true]);
    }

    public function index(Request $request, Authorizer $authz): JsonResponse
    {
        $me = $this->me($request);
        $see = $authz->reach($me, 'giving.view');
        abort_if($see === [], 403, 'You may not see giving.');
        $f = $request->validate(['status' => 'nullable|in:pending,paid,failed,mismatch,expired', 'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:200', 'all' => 'nullable|boolean']);
        $query = OnlinePayment::query()->where('church_id', $me->church_id)->whereIn('unit_id', $see)->when($f['status'] ?? null, fn ($q, $v) => $q->where('status', $v));
        $total = (clone $query)->count();
        $per = ($f['all'] ?? false) ? 5000 : ($f['per_page'] ?? 50);
        $page = ($f['all'] ?? false) ? 1 : ($f['page'] ?? 1);
        $rows = $query->with('fund:id,name', 'unit:id,name', 'gift:id,receipt_no', 'registration.event:id,title')->orderByDesc('created_at')
            ->offset(($page - 1) * $per)->limit($per)->get();

        return response()->json(['rows' => $rows->map(fn (OnlinePayment $p) => ['id' => $p->id, 'at' => $p->created_at->toIso8601String(), 'purpose' => $p->purpose,
            'what' => $p->purpose === 'gift' ? ($p->fund?->name ?? 'Gift') : ('Ticket: '.($p->registration?->event?->title ?? '')), 'unit' => $p->unit?->name,
            'name' => $p->name ?? 'Anonymous', 'amount_minor' => $p->amount_minor, 'currency' => $p->currency, 'provider' => PaymentSetting::PROVIDERS[$p->provider] ?? $p->provider,
            'reference' => $p->reference, 'provider_ref' => $p->provider_ref, 'channel' => $p->channel, 'status' => $p->status,
            'status_label' => OnlinePayment::STATUSES[$p->status] ?? $p->status, 'status_note' => $p->status_note, 'receipt_no' => $p->gift?->receipt_no ?? $p->registration?->receipt_no,
            'gift_id' => $p->gift_id]), 'total' => $total, 'page' => $page, 'per_page' => $per, 'statuses' => OnlinePayment::STATUSES]);
    }

    /** Ask the provider again now, rather than waiting for the scheduler. */
    public function check(Request $request, OnlinePayments $payments, Authorizer $authz, string $id): JsonResponse
    {
        $me = $this->me($request);
        $p = OnlinePayment::query()->where('church_id', $me->church_id)->whereIn('unit_id', $authz->reach($me, 'giving.record'))->findOrFail($id);
        $p = $payments->settle($p);

        return response()->json(['status' => $p->status, 'status_label' => OnlinePayment::STATUSES[$p->status] ?? $p->status, 'status_note' => $p->status_note]);
    }
}
