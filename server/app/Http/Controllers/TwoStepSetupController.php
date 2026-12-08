<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use ZionEX\Platform\Identity\AuthenticatorApp;

/**
 * A person sets up their own authenticator app: scan, type a code to prove it works, keep the recovery codes (shown
 * once). Turning it off needs the password and a current code.
 */
final class TwoStepSetupController
{
    private const SECRET = 'two_step.new_secret';

    public function start(Request $request, AuthenticatorApp $app): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if ($app->isEnabled($user)) {
            return response()->json(['message' => 'The authenticator app is already set up. Turn it off first to set up a new one.'], 422);
        }
        $secret = $app->generateSecret();
        $request->session()->put(self::SECRET, encrypt($secret));

        return response()->json(['secret' => $secret, 'qr' => $app->qrCodeDataUri($user, $secret, $user->church?->name)]);
    }

    public function confirm(Request $request, AuthenticatorApp $app): JsonResponse
    {
        $data = $request->validate(['code' => 'required|string|max:10']);
        /** @var User $user */
        $user = $request->user();
        $secret = $request->session()->has(self::SECRET) ? decrypt($request->session()->get(self::SECRET)) : null;
        if (! $secret || ! $app->verifyCode($data['code'], $secret, once: true)) {
            return response()->json(['message' => 'That code is not right. Type the code the app shows now.'], 422);
        }
        $codes = $app->generateRecoveryCodes();
        $user->saveAppAuthenticationSecret($secret);
        $app->saveRecoveryCodes($user, $codes);
        $request->session()->forget([self::SECRET, SignInController::NEEDS_SETUP]);

        return response()->json(['recovery_codes' => $codes]);
    }

    public function disable(Request $request, AuthenticatorApp $app): JsonResponse
    {
        $data = $request->validate(['password' => 'required|string', 'code' => 'required|string|max:10']);
        /** @var User $user */
        $user = $request->user();
        if (! Hash::check($data['password'], $user->password) || ! $app->verifyCode($data['code'], (string) $user->getAppAuthenticationSecret(), once: true)) {
            return response()->json(['message' => 'The password or the code is not right.'], 422);
        }
        if ($user->mustUseTwoStep() && ! $user->usesSignInCode()) {
            return response()->json(['message' => 'Your role needs a second step. Set up a new app instead of turning it off.'], 422);
        }
        $user->saveAppAuthenticationSecret(null);
        $app->saveRecoveryCodes($user, null);

        return response()->json(['two_step' => 'off']);
    }
}
