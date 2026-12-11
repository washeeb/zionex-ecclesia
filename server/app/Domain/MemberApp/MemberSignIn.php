<?php

namespace App\Domain\MemberApp;

use App\Domain\Members\MemberException;
use App\Domain\Messages\Gateways\Gateways;
use App\Domain\Messages\Messaging;
use App\Domain\Messages\MessagingException;
use App\Domain\Messages\Phone;
use App\Mail\MemberSignInLink;
use App\Models\Church;
use App\Models\Member;
use App\Models\MemberAccount;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use SensitiveParameter;
use Throwable;
use ZionEX\Platform\Audit\AuditLog;
use ZionEX\Platform\Audit\Recorder;

/**
 * How members sign in to the member app (part 11a, owner 2026-12-11): a code by SMS to the phone on their record, a
 * link by e-mail to the address on their record, a passkey, or a password they chose. Anyone on the register can,
 * with nothing for the office to do; records that are closed (moved away, died, left, erased) cannot.
 *
 * Nobody learns from the answers whether a number or address is on the register: the reply is the same either way.
 * Codes and links work once, for a few minutes; only their hashes are kept. Several people may share a phone or an
 * address (a family): after the code, the person chooses who they are among those records only.
 */
final class MemberSignIn
{
    public const CODE_MINUTES = 10;

    public const LINK_MINUTES = 15;

    public const SENDS = 3;

    public const TRIES = 5;

    private const CODE = 'member_app.code';

    public function __construct(private readonly Recorder $recorder, private readonly AuditLog $audit, private readonly Messaging $messaging, private readonly Gateways $gateways) {}

    /** Whether this is an e-mail address (else a phone number). */
    public static function isEmail(string $to): bool
    {
        return str_contains($to, '@');
    }

    /**
     * Open records reached at this phone number or e-mail address.
     *
     * @return Collection<int, Member>
     */
    public function find(string $to): Collection
    {
        $church = Church::query()->first();
        if (! $church || trim($to) === '') {
            return collect();
        }
        $open = Member::query()->where('church_id', $church->id)->where('status', 'active');
        if (self::isEmail($to)) {
            return $open->where('email', mb_strtolower(trim($to)))->orderBy('number')->get();
        }
        $cc = $this->messaging->settings($church->id)->country_code ?: '233';
        $number = Phone::normalise($to, $cc);
        if ($number === null) {
            return collect();
        }

        // Phones are kept as typed: narrow by the last nine digits in the database, then compare written the same way.
        return $open->whereNotNull('phone')->whereRaw("regexp_replace(phone, '\\D', '', 'g') LIKE ?", ['%'.substr($number, -9)])
            ->orderBy('number')->get()->filter(fn (Member $m) => Phone::normalise($m->phone, $cc) === $number)->values();
    }

    /**
     * Send a sign-in code (phone) or link (e-mail). The answer is the same whether or not anyone was found.
     *
     * @return array{by: string, message: string}
     */
    public function send(string $to): array
    {
        $church = Church::query()->firstOrFail();
        $email = self::isEmail($to);
        if (! $email && ! $this->messaging->settings($church->id)->sms_provider) {
            throw new MemberException('This church does not send codes by SMS yet. Use your e-mail address or your password.');
        }
        $key = 'member-app-send:'.mb_strtolower(trim($to));
        if (RateLimiter::tooManyAttempts($key, self::SENDS)) {
            throw new MemberException('Three were sent in the last '.self::CODE_MINUTES.' minutes. Wait, then try again.');
        }
        RateLimiter::hit($key, self::CODE_MINUTES * 60);
        $people = $this->find($to);

        if ($email) {
            if ($people->isNotEmpty()) {
                $token = Str::random(48);
                Cache::put('member-app-link:'.hash('sha256', $token), $people->pluck('id')->all(), now()->addMinutes(self::LINK_MINUTES));
                try {
                    Mail::to(mb_strtolower(trim($to)))->send(new MemberSignInLink($church->name, url('/my/sign-in/link?token='.$token), self::LINK_MINUTES));
                } catch (Throwable) {
                    throw new MemberException('The e-mail could not be sent. Try again in a few minutes, or use your phone number.');
                }
            }

            return ['by' => 'email', 'message' => 'If that address is on a church record, a sign-in link is on its way to it. It works once, for '.self::LINK_MINUTES.' minutes.'];
        }

        if ($people->isNotEmpty()) {
            $settings = $this->messaging->settings($church->id);
            $code = str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);
            session()->put(self::CODE, [Hash::make($code), now()->addMinutes(self::CODE_MINUTES)->getTimestamp(), $people->pluck('id')->all(), 0]);
            $name = $church->short_name ?: $church->name;
            try {
                $sent = $this->gateways->for($settings)->send($settings->sms_sender, [['to' => Phone::normalise($to, $settings->country_code ?: '233'),
                    'text' => "{$code} is your {$name} sign-in code. It works once, for ".self::CODE_MINUTES.' minutes. Do not share it with anyone.']])[0];
            } catch (MessagingException) {
                $sent = ['ok' => false];
            }
            if (! $sent['ok']) {
                session()->forget(self::CODE);
                throw new MemberException('The SMS could not be sent. Try again in a few minutes, or use your e-mail address.');
            }
        }

        return ['by' => 'sms', 'message' => 'If that number is on a church record, a code is on its way to it. It works once, for '.self::CODE_MINUTES.' minutes.'];
    }

    /**
     * The people a right code was sent for (still open), or null when the code is wrong or spent.
     *
     * @return Collection<int, Member>|null
     */
    public function checkCode(#[SensitiveParameter] string $code): ?Collection
    {
        [$hash, $until, $ids, $tries] = session(self::CODE) ?? [null, 0, [], 0];
        if (! $hash || now()->getTimestamp() > $until || $tries >= self::TRIES) {
            session()->forget(self::CODE);

            return null;
        }
        if (! Hash::check(trim($code), $hash)) {
            session()->put(self::CODE, [$hash, $until, $ids, $tries + 1]);

            return null;
        }
        session()->forget(self::CODE);

        return $this->stillOpen($ids);
    }

    /** @return Collection<int, Member>|null the people the link was sent for, or null when it is wrong or spent */
    public function checkLink(#[SensitiveParameter] string $token): ?Collection
    {
        $ids = Cache::pull('member-app-link:'.hash('sha256', trim($token)));

        return is_array($ids) ? $this->stillOpen($ids) : null;
    }

    /** The account whose password this is, among the records at this phone or address. */
    public function withPassword(string $to, #[SensitiveParameter] string $password): ?MemberAccount
    {
        $ids = $this->find($to)->pluck('id');

        return MemberAccount::query()->whereIn('member_id', $ids)->whereNotNull('password')->get()
            ->first(fn (MemberAccount $a) => Hash::check($password, $a->password));
    }

    /** The member's account, made at their first sign-in (audited). */
    public function accountFor(Member $member): MemberAccount
    {
        return $this->recorder->transaction(function () use ($member) {
            $account = MemberAccount::query()->where('member_id', $member->id)->lockForUpdate()->first();
            if ($account) {
                return $account;
            }
            $account = new MemberAccount(['church_id' => $member->church_id, 'member_id' => $member->id]);
            $account->setRelation('member', $member);

            return $this->recorder->save($account->actor(), $account, 'member_account.created');
        });
    }

    /** Record a sign-in (how, never a code or password). */
    public function signedIn(MemberAccount $account, string $how): void
    {
        DB::table('member_accounts')->where('id', $account->id)->update(['last_signed_in_at' => now()]);
        $this->recorder->transaction(fn () => $this->audit->record($account->actor(), 'member.signed_in', $account, ['how' => [null, $how]]));
    }

    /** A member's own password: at least 12 characters, mixing letters with numbers or symbols (as for staff). */
    public function setPassword(MemberAccount $account, #[SensitiveParameter] string $password): void
    {
        if (mb_strlen($password) < 12 || preg_match('/^(\d+|[a-z]+|[A-Z]+)$/', $password)) {
            throw new MemberException('Use a password of at least 12 characters, mixing letters with numbers or symbols.');
        }
        $had = $account->password !== null;
        $account->password = $password;
        $this->recorder->save($account->actor(), $account, $had ? 'member_account.password_changed' : 'member_account.password_set');
    }

    /** @param  list<string>  $ids  @return Collection<int, Member> */
    private function stillOpen(array $ids): Collection
    {
        return Member::query()->whereIn('id', $ids)->where('status', 'active')->orderBy('number')->get();
    }
}
