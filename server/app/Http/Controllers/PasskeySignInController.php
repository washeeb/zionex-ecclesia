<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Security\SupportAlert;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Spatie\LaravelPasskeys\Actions\FindPasskeyToAuthenticateAction;
use Spatie\LaravelPasskeys\Events\PasskeyUsedToAuthenticateEvent;
use Spatie\LaravelPasskeys\Http\Requests\AuthenticateUsingPasskeysRequest;
use Spatie\LaravelPasskeys\Support\Config;
use Throwable;
use ZionEX\Platform\Audit\AuditLog;

/**
 * Sign-in with a passkey (JSON). The device has checked the person (PIN, fingerprint, face), so it counts as both
 * steps. Closed accounts are refused; the sign-in is audited. Written in full rather than extending spatie's
 * controller, whose responses are redirects.
 */
final class PasskeySignInController
{
    public function __invoke(AuthenticateUsingPasskeysRequest $request): JsonResponse
    {
        $options = $request->session()->pull('passkey-authentication-options');
        try {
            $passkey = blank($options) ? null : Config::getAction('find_passkey', FindPasskeyToAuthenticateAction::class)
                ->execute($request->input('start_authentication_response'), $options);
        } catch (Throwable) {
            $passkey = null; // a malformed or forged answer from the browser
        }
        $user = $passkey?->authenticatable;
        if (! $user instanceof User) {
            return response()->json(['message' => 'That passkey was not recognised. Try again, or sign in with your password.'], 422);
        }
        if (! $user->is_active) {
            return response()->json(['message' => 'This passkey does not belong to an open account.'], 422);
        }

        Auth::guard('web')->login($user, $request->boolean('remember'));
        $request->session()->regenerate();
        $request->session()->forget(SignInController::NEEDS_SETUP);
        DB::table('users')->where('id', $user->id)->update(['last_signed_in_at' => now()]);
        DB::transaction(fn () => app(AuditLog::class)->record($user->actor(), 'auth.signed_in_passkey', $user));
        event(new PasskeyUsedToAuthenticateEvent($passkey, $request));
        SupportAlert::signedIn($user, 'with a passkey');

        return response()->json(['step' => 'signed_in']);
    }
}
