<?php

namespace App\Domain\Payments;

use App\Domain\Events\Events;
use App\Domain\Giving\Giving;
use App\Domain\Licensing\Licence;
use App\Domain\Payments\Gateways\Gateways;
use App\Domain\Projects\ProjectException;
use App\Domain\Projects\Projects;
use App\Models\Church;
use App\Models\ChurchUnit;
use App\Models\EventRegistration;
use App\Models\GivingFund;
use App\Models\Member;
use App\Models\OnlinePayment;
use App\Models\PaymentSetting;
use App\Models\User;
use App\Security\Authorizer;
use Illuminate\Support\Str;
use ZionEX\Platform\Audit\Actor;
use ZionEX\Platform\Audit\Recorder;

/**
 * Paying online (part 7c, in the giving paid extra). Anyone may give on the church's giving page, and a person sent a
 * pay link may pay for an event ticket. A payment counts only once Zoe has asked the provider itself and the amount
 * and currency are the ones asked for: then the gift is recorded (with a receipt number) or the ticket marked paid,
 * once, however many times the payer comes back or the provider sends its notice.
 */
final class OnlinePayments
{
    public const MIN_MINOR = 100;

    public const MAX_MINOR = 10_000_000; // 100,000.00 in one payment

    public function __construct(private readonly Recorder $recorder, private readonly Authorizer $authz, private readonly Gateways $gateways,
        private readonly Licence $licence, private readonly Giving $giving, private readonly Events $events) {}

    public function settings(string $churchId): PaymentSetting
    {
        return PaymentSetting::query()->find($churchId) ?? new PaymentSetting(['church_id' => $churchId]);
    }

    /**
     * Provider, keys (a blank key keeps the one saved; keys are never shown back) and what is open.
     *
     * @param  array<string, mixed>  $d  provider, keys{}, giving_open, events_open
     */
    public function saveSettings(User $by, array $d): PaymentSetting
    {
        if (! $this->authz->allows($by, 'finance.manage')) {
            throw new PaymentException('Only those who keep the accounts church-wide may change the payment settings.');
        }
        $s = $this->settings($by->church_id);
        $provider = filled($d['provider'] ?? null) ? (string) $d['provider'] : null;
        if ($provider !== null && ! isset(PaymentSetting::PROVIDERS[$provider])) {
            throw new PaymentException('Choose a payment provider.');
        }
        $keys = $provider === $s->provider ? (array) ($s->credentials ?? []) : [];
        foreach (array_keys(PaymentSetting::KEYS[$provider] ?? []) as $k) {
            $v = trim((string) ($d['keys'][$k] ?? ''));
            if ($v !== '') {
                $keys[$k] = $v;
            }
        }
        if ($provider === 'custom') {
            foreach (['start_url', 'status_url'] as $k) {
                if (isset($keys[$k]) && ! str_starts_with($keys[$k], 'https://')) {
                    throw new PaymentException('The gateway\'s addresses must start with https://.');
                }
            }
        }
        $s->fill(['provider' => $provider, 'credentials' => $provider ? $keys : null, 'giving_open' => (bool) ($d['giving_open'] ?? false),
            'events_open' => (bool) ($d['events_open'] ?? false)]);
        if (($s->giving_open || $s->events_open) && ! $s->ready()) {
            throw new PaymentException('Fill in every key for '.(PaymentSetting::PROVIDERS[$provider] ?? 'the provider').' before opening online payments.');
        }

        return $this->recorder->transaction(fn () => $this->recorder->save($by->actor(), $s, 'payment_settings.changed'));
    }

    /** The church whose giving page this installation serves, when online giving is open; otherwise why not. */
    public function openFor(string $what): Church
    {
        $church = Church::query()->orderBy('created_at')->first();
        $s = $church ? $this->settings($church->id) : null;
        $licensed = $this->licence->hasExtra('giving') && ! $this->licence->status()['read_only'];
        if (! $church || ! $licensed || ! $s?->ready() || ! ($what === 'gift' ? $s->giving_open : $s->events_open)) {
            throw new PaymentException($what === 'gift' ? 'Online giving is not open at the moment.' : 'Paying online is not open at the moment.');
        }

        return $church;
    }

    /**
     * A gift from the giving page: a fund, a place, an amount, and who is giving (a name, or none for anonymous).
     *
     * @param  array<string, mixed>  $d  fund_id, unit_id, amount_minor, name, phone, email
     */
    public function startGift(array $d, string $returnUrl, string $notifyUrl): OnlinePayment
    {
        $church = $this->openFor('gift');
        $fund = GivingFund::query()->where('church_id', $church->id)->where('is_active', true)->find($d['fund_id'] ?? null);
        $unit = ChurchUnit::query()->where('church_id', $church->id)->where('is_active', true)->find($d['unit_id'] ?? null);
        if (! $fund || ! $unit) {
            throw new PaymentException('Choose what the gift is for and where you worship.');
        }
        $amount = (int) ($d['amount_minor'] ?? 0);
        if ($amount < self::MIN_MINOR || $amount > self::MAX_MINOR) {
            throw new PaymentException('Give an amount from '.$this->money(self::MIN_MINOR, $church).' to '.$this->money(self::MAX_MINOR, $church).'.');
        }

        // Towards a project the church offers on its giving page (part 8b).
        $project = null;
        if (filled($d['project_id'] ?? null)) {
            try {
                $project = app(Projects::class)->forMoney((string) $d['project_id'], $unit);
            } catch (ProjectException $e) {
                throw new PaymentException($e->getMessage());
            }
            if (! $project->give_online) {
                throw new PaymentException('Choose a project from the list.');
            }
        }

        return $this->start($church, ['purpose' => 'gift', 'unit_id' => $unit->id, 'fund_id' => $fund->id, 'amount_minor' => $amount, 'project_id' => $project?->id,
            'member_id' => $this->memberOf($church, $d)],
            $d, mb_substr(($project ? "{$project->name} · " : '')."{$fund->name} · {$church->name}", 0, 120), $returnUrl, $notifyUrl);
    }

    /** An event ticket, from the pay link the church sent: the full amount owed. */
    public function startEvent(EventRegistration $r, array $d, string $returnUrl, string $notifyUrl): OnlinePayment
    {
        $church = $this->openFor('event');
        if ($r->church_id !== $church->id || $r->status !== 'confirmed' || ! $r->needsPayment()) {
            throw new PaymentException($r->paid_at ? 'This ticket is already paid. Thank you.' : 'This ticket cannot be paid online. Please speak to the church.');
        }
        $d += ['name' => $r->personName(), 'phone' => $r->phone, 'email' => $r->email];

        return $this->start($church, ['purpose' => 'event', 'registration_id' => $r->id, 'unit_id' => $r->event?->unit_id, 'amount_minor' => $r->amount_minor,
            'member_id' => $this->memberOf($church, $d)],
            $d, mb_substr("{$r->event?->title} · {$church->name}", 0, 120), $returnUrl, $notifyUrl);
    }

    /** The member giving or paying in the member app (part 11b), passed by the server, never by the payer's form. */
    private function memberOf(Church $church, array $d): ?string
    {
        $member = isset($d['member']) && $d['member'] instanceof Member ? $d['member'] : null;
        if ($member && ($member->church_id !== $church->id || $member->status !== 'active')) {
            throw new PaymentException('Your church record is closed, so you cannot give here. Speak to the church office.');
        }

        return $member?->id;
    }

    /** @param array<string, mixed> $row @param array<string, mixed> $who */
    private function start(Church $church, array $row, array $who, string $description, string $returnUrl, string $notifyUrl): OnlinePayment
    {
        $s = $this->settings($church->id);
        $name = trim((string) ($who['name'] ?? '')) ?: null;
        $email = trim((string) ($who['email'] ?? '')) ?: null;
        $phone = trim((string) ($who['phone'] ?? '')) ?: null;
        if ($email !== null && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new PaymentException('Check the e-mail address.');
        }
        if ($email === null && in_array($s->provider, ['paystack', 'flutterwave'], true)) {
            throw new PaymentException('Give an e-mail address: '.PaymentSetting::PROVIDERS[$s->provider].' sends the payment receipt there.');
        }
        $reference = Church::codeOf($church->id).'-'.strtoupper(Str::random(16)); // the church's code first, like its other numbers
        $payment = new OnlinePayment($row + ['church_id' => $church->id, 'name' => $name ? mb_substr($name, 0, 120) : null, 'phone' => $phone ? mb_substr($phone, 0, 30) : null,
            'email' => $email ? mb_substr($email, 0, 150) : null, 'currency' => (string) ($church->currency ?: 'GHS'), 'provider' => $s->provider, 'reference' => $reference]);
        $actor = Actor::system($church->id, 'Online payments', 'web');
        $this->recorder->transaction(fn () => $this->recorder->save($actor, $payment, 'online_payment.started'));

        $url = $returnUrl.(str_contains($returnUrl, '?') ? '&' : '?').'ref='.$reference;
        try {
            $started = $this->gateways->for($s)->start(['reference' => $reference, 'amount_minor' => $payment->amount_minor, 'currency' => $payment->currency,
                'description' => $description, 'name' => $name, 'email' => $email, 'phone' => $phone, 'return_url' => $url, 'notify_url' => $notifyUrl]);
        } catch (PaymentException $e) {
            $payment->fill(['status' => 'failed', 'status_note' => mb_substr($e->getMessage(), 0, 255)]);
            $this->recorder->transaction(fn () => $this->recorder->save($actor, $payment, 'online_payment.not_started'));
            throw $e;
        }
        if (! str_starts_with($started['checkout_url'], 'https://')) {
            throw new PaymentException('The payment provider did not give a payment page. Please try again later.');
        }
        $payment->fill(['checkout_url' => $started['checkout_url'], 'provider_ref' => $started['provider_ref'] ? mb_substr((string) $started['provider_ref'], 0, 100) : null]);

        return $this->recorder->transaction(fn () => $this->recorder->save($actor, $payment, 'online_payment.sent_to_provider'));
    }

    /**
     * Asks the provider what became of a payment still waiting, and records it once: a gift, or the ticket paid.
     * Paid for a different amount or currency: kept apart for the church to look at, nothing recorded.
     */
    public function settle(OnlinePayment $p): OnlinePayment
    {
        if ($p->status !== 'pending') {
            return $p;
        }
        $s = $this->settings($p->church_id);
        try {
            $state = $this->gateways->for($s, $p->provider)->check($p->reference);
        } catch (PaymentException $e) {
            $p->forceFill(['checked_at' => now(), 'status_note' => mb_substr($e->getMessage(), 0, 255)])->saveQuietly();

            return $p;
        }
        $actor = Actor::system($p->church_id, 'Online payments', 'web');

        return $this->recorder->transaction(function () use ($p, $state, $actor) {
            $p = OnlinePayment::query()->lockForUpdate()->findOrFail($p->id);
            if ($p->status !== 'pending') {
                return $p; // the other notice got here first
            }
            $p->fill(['checked_at' => now(), 'provider_ref' => $state['provider_ref'] ? mb_substr($state['provider_ref'], 0, 100) : $p->provider_ref,
                'channel' => $state['channel']]);
            if ($state['state'] === 'pending') {
                $p->saveQuietly();

                return $p;
            }
            if ($state['state'] === 'failed') {
                $p->fill(['status' => 'failed', 'status_note' => $state['said'] ? mb_substr((string) $state['said'], 0, 255) : null]);

                return $this->recorder->save($actor, $p, 'online_payment.failed');
            }
            if ($state['amount_minor'] !== $p->amount_minor || strtoupper((string) $state['currency']) !== $p->currency) {
                $p->fill(['status' => 'mismatch', 'paid_at' => now(), 'status_note' => 'The provider reports '.($state['currency'] ?? '?').' '
                    .number_format(($state['amount_minor'] ?? 0) / 100, 2).'; nothing was recorded. Check it with the provider.']);

                return $this->recorder->save($actor, $p, 'online_payment.amount_differs');
            }
            $p->fill(['status' => 'paid', 'paid_at' => now(), 'status_note' => null]);
            if ($p->purpose === 'gift') {
                $gift = $this->giving->recordOnline($p);
                $p->gift_id = $gift->id;
            } else {
                $this->events->payOnline($p->registration()->lockForUpdate()->firstOrFail(), $p->provider_ref ?? $p->reference);
            }

            return $this->recorder->save($actor, $p, 'online_payment.paid');
        });
    }

    /** Payments still waiting: checked again by the scheduler; given up after two days. @return int how many changed */
    public function settleWaiting(): int
    {
        $n = 0;
        OnlinePayment::query()->where('status', 'pending')->where('created_at', '<', now()->subMinutes(2))
            ->where(fn ($q) => $q->whereNull('checked_at')->orWhere('checked_at', '<', now()->subMinutes(4)))->orderBy('created_at')->limit(100)->get()
            ->each(function (OnlinePayment $p) use (&$n) {
                if ($p->created_at->lt(now()->subDays(2))) {
                    $p->fill(['status' => 'expired', 'status_note' => 'No word from the provider for two days.']);
                    $this->recorder->transaction(fn () => $this->recorder->save(Actor::system($p->church_id, 'Online payments', 'cli'), $p, 'online_payment.expired'));
                    $n++;

                    return;
                }
                $n += $this->settle($p)->status !== 'pending' ? 1 : 0;
            });

        return $n;
    }

    private function money(int $minor, Church $church): string
    {
        return ($church->currency ?: 'GHS').' '.number_format($minor / 100, 2);
    }
}
