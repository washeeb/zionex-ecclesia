<?php

namespace App\Http\Controllers\MemberApp;

use App\Domain\Events\EventException;
use App\Domain\Events\Events;
use App\Domain\Payments\OnlinePayments;
use App\Domain\Payments\PaymentException;
use App\Domain\Projects\Projects;
use App\Http\Controllers\PayController;
use App\Models\Event;
use App\Models\EventRegistration;
use App\Models\EventTicket;
use App\Models\Gift;
use App\Models\GivingFund;
use App\Models\MemberAccount;
use App\Models\OnlinePayment;
use App\Models\PaymentSetting;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Giving and events in the member app (part 11b): give by mobile money or card on the church's payment provider's
 * page (the gift lands on the member's record), see one's own giving, register for events at one's assembly or above,
 * and pay a ticket. The existing online payments do the work: the provider's notice, the check with the provider,
 * receipts. Giving online also needs the giving extra and the church's online giving open.
 */
final class MemberGivingController
{
    public function __construct(private readonly OnlinePayments $payments, private readonly Events $events) {}

    public function giving(): JsonResponse
    {
        $member = $this->me()->member;
        $open = true;
        try {
            $this->payments->openFor('gift');
        } catch (PaymentException) {
            $open = false;
        }
        $gifts = Gift::query()->where('member_id', $member->id)->with('fund:id,name')->orderByDesc('given_on')->orderByDesc('created_at')->limit(200)->get();
        $s = $this->payments->settings($member->church_id);

        return response()->json([
            'open' => $open,
            'currency' => $member->unit?->church?->currency ?: 'GHS',
            'provider' => $open ? (PaymentSetting::PROVIDERS[$s->provider] ?? null) : null,
            'needs_email' => $open && in_array($s->provider, ['paystack', 'flutterwave'], true) && ! $member->email,
            'funds' => $open ? GivingFund::query()->where('church_id', $member->church_id)->where('is_active', true)->orderBy('sort')->orderBy('name')->get(['id', 'name']) : [],
            'projects' => $open && Projects::moneyOn() ? Project::query()->where('church_id', $member->church_id)->where('give_online', true)
                ->whereIn('status', Project::OPEN)->whereIn('unit_id', $this->events->placesFor($member))->orderBy('name')->get(['id', 'name']) : [],
            'gifts' => $gifts->map(fn (Gift $g) => ['id' => $g->id, 'given_on' => $g->given_on, 'fund' => $g->fund?->name, 'amount_minor' => $g->amount_minor,
                'currency' => $g->currency, 'receipt_no' => $g->receipt_no, 'method' => $g->method])->values(),
            'this_year_minor' => (int) Gift::query()->where('member_id', $member->id)->whereYear('given_on', now()->year)->sum('amount_minor'),
        ]);
    }

    public function give(Request $request): JsonResponse
    {
        $d = $request->validate(['fund_id' => 'required|uuid', 'amount_minor' => 'required|integer', 'project_id' => 'nullable|uuid', 'email' => 'nullable|email|max:150']);
        $member = $this->me()->member;
        $p = $this->payments->startGift(['fund_id' => $d['fund_id'], 'unit_id' => $member->unit_id, 'amount_minor' => $d['amount_minor'], 'project_id' => $d['project_id'] ?? null,
            'name' => $member->name(), 'phone' => $member->phone, 'email' => $d['email'] ?? $member->email, 'member' => $member], url('/my/payment'), PayController::notifyUrl());

        return response()->json(['checkout_url' => $p->checkout_url, 'reference' => $p->reference], 201);
    }

    /** How a payment the member started went: asked of the provider when still waiting. Only the member's own. */
    public function payment(string $reference): JsonResponse
    {
        $p = OnlinePayment::query()->where('reference', $reference)->where('member_id', $this->me()->member_id)->firstOrFail();
        $p = $this->payments->settle($p);

        return response()->json(['status' => $p->status, 'purpose' => $p->purpose, 'amount_minor' => $p->amount_minor, 'currency' => $p->currency,
            'what' => $p->purpose === 'gift' ? $p->fund?->name : $p->registration?->event?->title,
            'receipt_no' => $p->purpose === 'gift' ? $p->gift?->receipt_no : $p->registration?->receipt_no, 'reference' => $p->reference]);
    }

    public function events(): JsonResponse
    {
        $member = $this->me()->member;
        $mine = EventRegistration::query()->where('member_id', $member->id)->where('status', '!=', 'cancelled')->get()->keyBy('event_id');
        $events = $this->events->forMember($member)->with(['unit:id,name', 'tickets' => fn ($t) => $t->where('is_active', true)->orderBy('price_minor')])
            ->orderBy('starts_at')->limit(100)->get();
        $payOpen = true;
        try {
            $this->payments->openFor('event');
        } catch (PaymentException) {
            $payOpen = false;
        }

        return response()->json(['pay_online' => $payOpen, 'events' => $events->map(function (Event $e) use ($mine) {
            $r = $mine[$e->id] ?? null;
            $left = $e->capacity === null ? null : max(0, $e->capacity - $e->seatsTaken());

            return ['id' => $e->id, 'title' => $e->title, 'description' => $e->description, 'venue' => $e->venue, 'starts_at' => $e->starts_at, 'ends_at' => $e->ends_at,
                'place' => $e->unit?->name, 'registration' => $e->registration && (! $e->registration_closes_at || now()->lte($e->registration_closes_at)),
                'seats_left' => $left, 'waitlist' => (bool) $e->waitlist,
                'tickets' => $e->tickets->map(fn (EventTicket $t) => ['id' => $t->id, 'name' => $t->name, 'price_minor' => $t->price_minor, 'currency' => $t->currency,
                    'left' => $t->capacity === null ? null : max(0, $t->capacity - $e->seatsTaken($t->id))])->values(),
                'mine' => $r ? $this->registration($r) : null];
        })->values()]);
    }

    public function register(Request $request, string $id): JsonResponse
    {
        $d = $request->validate(['ticket_id' => 'required|uuid', 'seats' => 'required|integer|min:1|max:20']);
        $ticket = EventTicket::query()->where('event_id', $id)->findOrFail($d['ticket_id']);
        try {
            $r = $this->events->registerMember($this->me(), $ticket, (int) $d['seats']);
        } catch (EventException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($this->registration($r->load('ticket')), 201);
    }

    public function payTicket(Request $request, string $id): JsonResponse
    {
        $d = $request->validate(['email' => 'nullable|email|max:150']);
        $member = $this->me()->member;
        $r = EventRegistration::query()->where('member_id', $member->id)->with('event')->findOrFail($id);
        $p = $this->payments->startEvent($r, array_filter(['email' => $d['email'] ?? null]) + ['member' => $member], url('/my/payment'), PayController::notifyUrl());

        return response()->json(['checkout_url' => $p->checkout_url, 'reference' => $p->reference], 201);
    }

    /** @return array<string, mixed> */
    private function registration(EventRegistration $r): array
    {
        return ['id' => $r->id, 'status' => $r->status, 'code' => $r->status === 'confirmed' ? $r->code : null, 'seats' => $r->seats, 'ticket' => $r->ticket?->name,
            'amount_minor' => $r->amount_minor, 'currency' => $r->currency, 'paid' => $r->paid_at !== null, 'needs_payment' => $r->status === 'confirmed' && $r->needsPayment(),
            'receipt_no' => $r->receipt_no, 'reference' => $r->reference()];
    }

    private function me(): MemberAccount
    {
        /** @var MemberAccount */
        return Auth::guard('member')->user();
    }
}
