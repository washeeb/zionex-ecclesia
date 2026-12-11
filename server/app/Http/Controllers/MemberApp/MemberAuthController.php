<?php

namespace App\Http\Controllers\MemberApp;

use App\Domain\MemberApp\FindMemberPasskey;
use App\Domain\MemberApp\MemberSignIn;
use App\Models\Member;
use App\Models\MemberAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;
use ZionEX\Platform\Identity\Passkeys\AuthenticationOptions;

/**
 * Members signing in to the member app (part 11a; JSON, session cookie, guard "member"). Four ways: a code by SMS,
 * a link by e-mail, a password, a passkey. When several open records share the phone or address (a family), the
 * person chooses who they are among those records only. Every sign-in is audited (how, never a code or password).
 */
final class MemberAuthController
{
    private const CHOOSE = 'member_app.choose';

    public function __construct(private readonly MemberSignIn $signIn) {}

    /** Send a code by SMS (phone) or a link by e-mail (address). The answer never says whether the record exists. */
    public function send(Request $request): JsonResponse
    {
        $data = $request->validate(['to' => 'required|string|max:150']);

        return response()->json($this->signIn->send($data['to']));
    }

    public function code(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => 'required|string|max:12']);
        $people = $this->signIn->checkCode($data['code']);

        return $people === null || $people->isEmpty()
            ? response()->json(['message' => 'That code is not right, or it has run out. Check it, or ask for a new one.'], 422)
            : $this->finish($request, $people, 'sms_code');
    }

    public function link(Request $request): JsonResponse
    {
        $data = $request->validate(['token' => 'required|string|max:100']);
        $people = $this->signIn->checkLink($data['token']);

        return $people === null || $people->isEmpty()
            ? response()->json(['message' => 'That sign-in link has been used or has run out. Ask for a new one.'], 422)
            : $this->finish($request, $people, 'email_link');
    }

    /** After a code or link reached several people: who is signing in, among those only. */
    public function choose(Request $request): JsonResponse
    {
        $data = $request->validate(['member_id' => 'required|uuid']);
        [$ids, $how] = $request->session()->get(self::CHOOSE) ?? [[], null];
        $member = in_array($data['member_id'], $ids, true) ? Member::query()->whereKey($data['member_id'])->where('status', 'active')->first() : null;
        if (! $member) {
            return response()->json(['message' => 'Start again with your phone number or e-mail address.'], 422);
        }
        $request->session()->forget(self::CHOOSE);

        return $this->signInAs($request, $this->signIn->accountFor($member), $how);
    }

    public function password(Request $request): JsonResponse
    {
        $data = $request->validate(['to' => 'required|string|max:150', 'password' => 'required|string|max:200', 'remember' => 'boolean']);
        $key = 'member-app-password:'.mb_strtolower(trim($data['to'])).'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            return response()->json(['message' => 'Too many tries. Wait '.RateLimiter::availableIn($key).' seconds and try again.'], 429);
        }
        $account = $this->signIn->withPassword($data['to'], $data['password']);
        if (! $account) {
            RateLimiter::hit($key, 60);

            return response()->json(['message' => 'That phone number or e-mail address and password do not match. You can also ask for a code.'], 422);
        }
        RateLimiter::clear($key);

        return $this->signInAs($request, $account, 'password', $request->boolean('remember'));
    }

    /** The challenge for signing in with a passkey. */
    public function passkeyOptions(): JsonResponse
    {
        return response()->json(json_decode(app(AuthenticationOptions::class)->execute(), true));
    }

    public function passkey(Request $request): JsonResponse
    {
        $request->validate(['start_authentication_response' => 'required|json']);
        $options = $request->session()->pull('passkey-authentication-options');
        try {
            $passkey = blank($options) ? null : app(FindMemberPasskey::class)->execute($request->input('start_authentication_response'), $options);
        } catch (Throwable) {
            $passkey = null; // a malformed or forged answer from the browser
        }
        $account = $passkey?->authenticatable;
        if (! $account instanceof MemberAccount || $account->member?->status !== 'active') {
            return response()->json(['message' => 'That passkey was not recognised. Try again, or ask for a code.'], 422);
        }

        return $this->signInAs($request, $account, 'passkey', $request->boolean('remember'));
    }

    public function me(Request $request): JsonResponse
    {
        /** @var MemberAccount $account */
        $account = Auth::guard('member')->user();
        $m = $account->member;

        return response()->json(['id' => $m->id, 'first_name' => $m->first_name, 'last_name' => $m->last_name, 'number' => $m->reference(),
            'has_password' => $account->password !== null, 'passkeys' => $account->passkeys()->count()]);
    }

    public function signOut(Request $request): JsonResponse
    {
        Auth::guard('member')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['signed_out' => true]);
    }

    /** @param  Collection<int, Member>  $people */
    private function finish(Request $request, Collection $people, string $how): JsonResponse
    {
        if ($people->count() === 1) {
            return $this->signInAs($request, $this->signIn->accountFor($people->first()), $how);
        }
        $request->session()->put(self::CHOOSE, [$people->pluck('id')->all(), $how]);

        // First names only, and only of the records this phone or address reached.
        return response()->json(['step' => 'choose', 'people' => $people->map(fn (Member $m) => ['id' => $m->id,
            'name' => trim($m->first_name.' '.mb_substr((string) $m->last_name, 0, 1).'.')])->values()]);
    }

    private function signInAs(Request $request, MemberAccount $account, string $how, bool $remember = false): JsonResponse
    {
        Auth::guard('member')->login($account, $remember);
        $request->session()->regenerate();
        $request->session()->put('member_app.signed_in_at', now()->getTimestamp());
        $this->signIn->signedIn($account, $how);

        return response()->json(['step' => 'signed_in']);
    }
}
