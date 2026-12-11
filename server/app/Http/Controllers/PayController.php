<?php

namespace App\Http\Controllers;

use App\Domain\Payments\Gateways\Gateways;
use App\Domain\Payments\OnlinePayments;
use App\Domain\Payments\PaymentException;
use App\Domain\Projects\Projects;
use App\Models\Church;
use App\Models\ChurchUnit;
use App\Models\EventRegistration;
use App\Models\GivingFund;
use App\Models\OnlinePayment;
use App\Models\PaymentSetting;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The public side of paying online (part 7c): the church's giving page, the page a payer comes back to, the event
 * pay link, and the provider's notices. Plain pages, no sign-in, light and quick on a phone.
 */
final class PayController
{
    public function __construct(private readonly OnlinePayments $payments) {}

    public function giveForm(Request $request): Response
    {
        try {
            $church = $this->payments->openFor('gift');
        } catch (PaymentException $e) {
            return $this->page('Giving', '<p>'.e($e->getMessage()).'</p>');
        }
        $funds = GivingFund::query()->where('church_id', $church->id)->where('is_active', true)->orderBy('sort')->orderBy('name')->get(['id', 'name']);
        $places = ChurchUnit::query()->where('church_id', $church->id)->where('is_active', true)
            ->orderByRaw("case level when 'head_office' then 0 when 'area' then 1 when 'district' then 2 else 3 end")->orderBy('name')->get(['id', 'name']);
        // Projects the church offers here (part 8b): open, marked for the giving page.
        $projects = Projects::moneyOn() ? Project::query()->where('church_id', $church->id)->where('give_online', true)->whereIn('status', Project::OPEN)
            ->with('unit:id,name')->orderBy('name')->get() : collect();
        $s = $this->payments->settings($church->id);
        $needsEmail = in_array($s->provider, ['paystack', 'flutterwave'], true);
        $old = fn (string $k) => e((string) $request->old($k, $request->query($k, '')));
        $options = fn ($rows, string $k) => $rows->map(fn ($r) => '<option value="'.e($r->id).'"'.($request->old($k, $request->query($k)) === $r->id ? ' selected' : '').'>'
            .e($r->name).'</option>')->implode('');
        $error = session('pay_error') ? '<p class="error" role="alert">'.e(session('pay_error')).'</p>' : '';

        return $this->page('Give to '.$church->name, $error.'<form method="post" action="'.e(url('/give')).'">'
            .'<input type="hidden" name="_token" value="'.e(csrf_token()).'">'
            .'<label>What is it for?<select name="fund_id" required>'.$options($funds, 'fund_id').'</select></label>'
            .'<label>Where do you worship?<select name="unit_id" required>'.$options($places, 'unit_id').'</select></label>'
            .($projects->isEmpty() ? '' : '<label>Towards a project <small>(optional)</small><select name="project_id"><option value="">None</option>'
                .$options($projects->map(fn (Project $p) => (object) ['id' => $p->id, 'name' => "{$p->name} ({$p->unit?->name})"]), 'project_id').'</select></label>')
            .'<label>Amount ('.e($church->currency ?: 'GHS').')<input name="amount" inputmode="decimal" required placeholder="0.00" value="'.$old('amount').'"></label>'
            .'<label>Your name <small>(leave empty to give anonymously; a name gets a receipt)</small><input name="name" maxlength="120" value="'.$old('name').'" autocomplete="name"></label>'
            .'<label>Phone<input name="phone" maxlength="30" inputmode="tel" value="'.$old('phone').'" autocomplete="tel"></label>'
            .'<label>E-mail'.($needsEmail ? '' : ' <small>(optional)</small>').'<input name="email" type="email" maxlength="150"'.($needsEmail ? ' required' : '')
            .' value="'.$old('email').'" autocomplete="email"></label>'
            .'<button type="submit">Continue to pay</button>'
            .'<p class="small">You pay on '.e(PaymentSetting::PROVIDERS[$s->provider] ?? 'the provider').'\'s secure page, by mobile money or card.</p></form>');
    }

    public function give(Request $request): RedirectResponse
    {
        $d = $request->validate(['fund_id' => 'required|uuid', 'unit_id' => 'required|uuid', 'amount' => 'required|string|max:20', 'name' => 'nullable|string|max:120',
            'phone' => 'nullable|string|max:30', 'email' => 'nullable|string|max:150', 'project_id' => 'nullable|uuid']);
        $amount = (float) str_replace([',', ' '], '', $d['amount']);
        try {
            $p = $this->payments->startGift($d + ['amount_minor' => (int) round($amount * 100)], url('/give/done'), $this->notifyUrl());
        } catch (PaymentException $e) {
            return back()->withInput()->with('pay_error', $e->getMessage());
        }

        return redirect()->away((string) $p->checkout_url);
    }

    /** Where the payer comes back: Zoe asks the provider, then says what happened. */
    public function done(Request $request): Response
    {
        $p = OnlinePayment::query()->where('reference', (string) $request->query('ref'))->first();
        if (! $p) {
            return $this->page('Payment', '<p>This payment was not found.</p>');
        }
        $p = $this->payments->settle($p);
        $what = $p->purpose === 'gift' ? e($p->fund?->name ?? 'gift') : 'event ticket';
        $amount = e($p->currency.' '.number_format($p->amount_minor / 100, 2));
        $body = match ($p->status) {
            'paid' => '<p><strong>Thank you.</strong> Your '.$what.' of '.$amount.' has been received.</p>'
                .($p->gift?->receipt_no ? '<p>Receipt number: <strong>'.e($p->gift->receipt_no).'</strong></p>' : '')
                .($p->purpose === 'event' && $p->registration?->receipt_no ? '<p>Receipt number: <strong>'.e($p->registration->receipt_no).'</strong></p>' : ''),
            'pending' => '<p>We are waiting for the payment provider to confirm your payment of '.$amount.'. If you approved it on your phone, it will be recorded within a few minutes; you can refresh this page.</p>',
            'mismatch' => '<p>Your payment was received, but the amount is not the one expected. The church will look into it.</p>',
            default => '<p>The payment of '.$amount.' did not go through, and nothing was taken. You can <a href="'.e(url('/give')).'">try again</a>.</p>',
        };

        return $this->page('Payment', $body.'<p class="small">Reference: '.e($p->reference).'</p>');
    }

    public function eventForm(Request $request, string $registration): Response
    {
        $r = EventRegistration::query()->with('event', 'ticket')->findOrFail($registration);
        try {
            $church = $this->payments->openFor('event');
        } catch (PaymentException $e) {
            return $this->page('Payment', '<p>'.e($e->getMessage()).'</p>');
        }
        if (! $r->needsPayment()) {
            return $this->page('Payment', $r->paid_at ? '<p>This ticket is already paid. Thank you.</p>' : '<p>This ticket has nothing to pay.</p>');
        }
        $s = $this->payments->settings($r->church_id);
        $email = in_array($s->provider, ['paystack', 'flutterwave'], true) && ! $r->email
            ? '<label>E-mail <small>(for the payment receipt)</small><input name="email" type="email" required maxlength="150" autocomplete="email"></label>' : '';
        $error = session('pay_error') ? '<p class="error" role="alert">'.e(session('pay_error')).'</p>' : '';

        return $this->page($r->event?->title ?? 'Event', $error.'<p>'.e($r->personName()).' · '.e($r->ticket?->name ?? 'Ticket').' × '.(int) $r->seats.'</p>'
            .'<p class="amount">'.e($church->currency ?: 'GHS').' '.number_format($r->amount_minor / 100, 2).'</p>'
            .'<form method="post" action="'.e($request->fullUrl()).'"><input type="hidden" name="_token" value="'.e(csrf_token()).'">'.$email
            .'<button type="submit">Pay now</button></form>');
    }

    public function payEvent(Request $request, string $registration): RedirectResponse
    {
        $r = EventRegistration::query()->with('event')->findOrFail($registration);
        try {
            $p = $this->payments->startEvent($r, ['email' => $request->input('email')], url('/give/done'), $this->notifyUrl());
        } catch (PaymentException $e) {
            return back()->with('pay_error', $e->getMessage());
        }

        return redirect()->away((string) $p->checkout_url);
    }

    /** The provider's notice: checked against the provider before anything is recorded. Always a quiet 200 when understood. */
    public function notice(Request $request, string $provider, Gateways $gateways): JsonResponse
    {
        $p = null;
        foreach (PaymentSetting::query()->where('provider', $provider)->get() as $s) {
            if (! $s->ready()) {
                continue;
            }
            $reference = $gateways->for($s)->noticeReference($request);
            $p = $reference ? OnlinePayment::query()->where('church_id', $s->church_id)->where('reference', $reference)->first() : null;
            if ($p) {
                break;
            }
        }
        if (! $p) {
            return response()->json(['ok' => false], 404);
        }
        $this->payments->settle($p);

        return response()->json(['ok' => true]);
    }

    /** Where the provider sends its notices (also used by the member app, part 11b). */
    public static function notifyUrl(): string
    {
        $provider = PaymentSetting::query()->value('provider') ?? 'none';

        return url("/payments/notice/{$provider}");
    }

    private function page(string $title, string $body): Response
    {
        $church = e((string) Church::query()->orderBy('created_at')->value('name'));
        $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            .'<meta name="robots" content="noindex"><title>'.e($title).'</title><style>'
            .'body{font-family:system-ui,sans-serif;max-width:30rem;margin:2.5rem auto;padding:0 1rem;line-height:1.5;color:#222;background:#fff}'
            .'h1{font-size:1.4rem;margin:0 0 .25rem}h2{font-size:1rem;font-weight:400;color:#666;margin:0 0 1.5rem}'
            .'label{display:block;margin:0 0 1rem;font-weight:600}small,.small{font-weight:400;color:#666;font-size:.85rem}'
            .'input,select{display:block;width:100%;box-sizing:border-box;margin-top:.3rem;padding:.6rem;font:inherit;border:1px solid #999;border-radius:6px;background:inherit;color:inherit}'
            .'button{font:inherit;font-weight:600;width:100%;padding:.75rem;border-radius:6px;border:0;background:#6b1a3a;color:#fff;cursor:pointer}'
            .'.error{padding:.75rem;border:1px solid #c33;border-radius:6px;color:#c33}.amount{font-size:1.6rem;font-weight:700}'
            .'@media(prefers-color-scheme:dark){body{background:#111;color:#eee}small,.small,h2{color:#aaa}input,select{border-color:#666}button{background:#c9a227;color:#111}}'
            .'</style></head><body><h1>'.$church.'</h1><h2>'.e($title).'</h2>'.$body.'</body></html>';

        return response($html)->header('Cache-Control', 'no-store');
    }
}
