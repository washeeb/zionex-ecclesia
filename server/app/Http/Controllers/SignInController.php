<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Security\SupportAlert;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use ZionEX\Platform\Audit\AuditLog;
use ZionEX\Platform\Identity\AuthenticatorApp;
use ZionEX\Platform\Identity\SignInCode;
use ZionEX\Platform\Identity\TwoStep;

/**
 * Staff sign-in (JSON, session cookie). Password first; then, when the person has one, the second step (the
 * authenticator app, a recovery code, or a code by message). A person whose role asks for a second step and has none
 * yet is signed in only to set one up (EnsureTwoStep). Every outcome is audited, never the password or a code.
 */
final class SignInController
{
    private const PENDING = 'signin.pending_user';

    public const NEEDS_SETUP = 'signin.must_set_up_two_step';

    public function password(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => 'required|string', 'password' => 'required|string', 'remember' => 'boolean']);
        $key = 'signin:'.mb_strtolower(trim($data['email'])).'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            return response()->json(['message' => 'Too many tries. Wait '.RateLimiter::availableIn($key).' seconds and try again.'], 429);
        }
        $user = User::query()->where('email', mb_strtolower(trim($data['email'])))->first();
        if (! $user || ! $user->is_active || ! Hash::check($data['password'], $user->password)) {
            RateLimiter::hit($key, 60);
            if ($user) {
                $this->audit($user, 'auth.sign_in_failed');
            }

            return response()->json(['message' => 'That e-mail address and password do not match an open account.'], 422);
        }
        RateLimiter::clear($key);

        if (TwoStep::has($user)) {
            $request->session()->put(self::PENDING, [$user->id, (bool) ($data['remember'] ?? false)]);
            $first = TwoStep::start($user);

            return response()->json(['step' => 'two_step', 'method' => $first, 'methods' => array_keys(TwoStep::enabled($user))]);
        }

        return $this->signIn($request, $user, (bool) ($data['remember'] ?? false), 'auth.signed_in', setUp: $user->mustUseTwoStep());
    }

    public function twoStep(Request $request): JsonResponse
    {
        $data = $request->validate(['method' => 'required|in:app,recovery,signin_code', 'code' => 'required|string|max:40']);
        [$id, $remember] = $request->session()->get(self::PENDING) ?? [null, false];
        $user = $id ? User::query()->find($id) : null;
        if (! $user || ! $user->is_active) {
            return response()->json(['message' => 'Start again with your e-mail address and password.'], 422);
        }
        if ($wait = TwoStep::tooManyTries($user)) {
            return response()->json(['message' => "Too many wrong codes. Wait {$wait} seconds and try again."], 429);
        }
        $app = app(AuthenticatorApp::class);
        $ok = match ($data['method']) {
            'app' => $app->isEnabled($user) && $app->verifyCode($data['code'], (string) $user->getAppAuthenticationSecret(), once: true),
            'recovery' => $app->isEnabled($user) && $app->verifyRecoveryCode($user, $data['code']),
            'signin_code' => $user->usesSignInCode() && app(SignInCode::class)->verify($user, $data['code']),
        };
        if (! $ok) {
            TwoStep::tried($user);
            $this->audit($user, 'auth.two_step_failed');

            return response()->json(['message' => 'That code is not right. Check it and try again.'], 422);
        }
        TwoStep::cleared($user);
        $request->session()->forget(self::PENDING);

        return $this->signIn($request, $user, $remember, $data['method'] === 'recovery' ? 'auth.signed_in_recovery_code' : 'auth.signed_in');
    }

    /** Send another code by message (or switch to it from the authenticator app). */
    public function resend(Request $request): JsonResponse
    {
        [$id] = $request->session()->get(self::PENDING) ?? [null];
        $user = $id ? User::query()->find($id) : null;
        if (! $user || ! $user->usesSignInCode()) {
            return response()->json(['message' => 'Start again with your e-mail address and password.'], 422);
        }
        $to = app(SignInCode::class)->send($user);

        return $to ? response()->json(['sent_to' => $to]) : response()->json(['message' => 'Three codes were sent in the last 10 minutes. Wait, then try again.'], 429);
    }

    public function signOut(Request $request): JsonResponse
    {
        if ($user = $request->user()) {
            $this->audit($user, 'auth.signed_out');
        }
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['signed_out' => true]);
    }

    public function me(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json([
            'id' => $user->id, 'name' => $user->name, 'email' => $user->email,
            'must_set_up_two_step' => (bool) $request->session()->get(self::NEEDS_SETUP),
            'must_change_password' => $user->must_change_password,
            'two_step' => array_keys(TwoStep::enabled($user)), 'passkeys' => $user->passkeys()->count(),
            'roles' => $user->roleAssignments()->with('role', 'unit', 'department', 'group')->get()->map(fn ($a) => ['role' => $a->role->key,
                'name' => $a->role->name, 'at' => $a->unit->name, 'department' => $a->department?->name, 'group' => $a->group?->name])->all(),
        ]);
    }

    private function signIn(Request $request, User $user, bool $remember, string $action, bool $setUp = false): JsonResponse
    {
        Auth::guard('web')->login($user, $remember);
        $request->session()->regenerate();
        $setUp ? $request->session()->put(self::NEEDS_SETUP, true) : $request->session()->forget(self::NEEDS_SETUP);
        DB::table('users')->where('id', $user->id)->update(['last_signed_in_at' => now()]);
        $this->audit($user, $action);
        SupportAlert::signedIn($user, $action === 'auth.signed_in_recovery_code' ? 'with a recovery code' : 'with a password');

        return response()->json(['step' => $setUp ? 'set_up_two_step' : ($user->must_change_password ? 'change_password' : 'signed_in')]);
    }

    private function audit(User $user, string $action): void
    {
        DB::transaction(fn () => app(AuditLog::class)->record($user->actor(), $action, $user));
    }
}
