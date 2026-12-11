<?php

namespace App\Http\Controllers\MemberApp;

use App\Domain\MemberApp\MemberSignIn;
use App\Models\MemberAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\LaravelPasskeys\Actions\GeneratePasskeyRegisterOptionsAction;
use Spatie\LaravelPasskeys\Actions\StorePasskeyAction;
use Spatie\LaravelPasskeys\Support\Config;
use Throwable;
use ZionEX\Platform\Audit\AuditLog;

/**
 * A signed-in member's own sign-in settings (part 11a): a password of their own, and passkeys (fingerprint or face
 * unlock on their phone, so no code is needed next time).
 */
final class MemberAccountController
{
    private const OPTIONS = 'member-passkey-registration-options';

    /** Signed in within this many minutes counts as "just now" for choosing a first password. */
    private const FRESH_MINUTES = 15;

    public function password(Request $request, MemberSignIn $signIn): JsonResponse
    {
        $data = $request->validate(['password' => 'required|string|max:200|confirmed', 'current' => 'nullable|string|max:200']);
        $account = $this->me();
        if ($account->password !== null) {
            if (! Hash::check((string) ($data['current'] ?? ''), $account->password)) {
                return response()->json(['message' => 'Your current password is not right.'], 422);
            }
        } elseif (now()->getTimestamp() - (int) $request->session()->get('member_app.signed_in_at', 0) > self::FRESH_MINUTES * 60) {
            return response()->json(['message' => 'Sign in again with a code or link first, then choose your password.'], 422);
        }
        $signIn->setPassword($account, $data['password']);

        return response()->json(['changed' => true]);
    }

    public function passkeys(): JsonResponse
    {
        return response()->json($this->me()->passkeys()->orderBy('created_at')->get(['id', 'name', 'last_used_at', 'created_at']));
    }

    public function passkeyOptions(Request $request): JsonResponse
    {
        $options = Config::getAction('generate_passkey_register_options', GeneratePasskeyRegisterOptionsAction::class)->execute($this->me());
        $request->session()->put(self::OPTIONS, $options);

        return response()->json(json_decode($options, true));
    }

    public function addPasskey(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => 'required|string|max:100', 'passkey' => 'required|json']);
        $account = $this->me();
        $options = $request->session()->pull(self::OPTIONS);
        try {
            $passkey = $options ? DB::transaction(function () use ($account, $data, $options, $request) {
                $passkey = app(StorePasskeyAction::class)->execute($account, $data['passkey'], $options, $request->getHost(), ['name' => trim($data['name'])]);
                app(AuditLog::class)->record($account->actor(), 'member.passkey_added', $account, ['passkey' => [null, $passkey->name]]);

                return $passkey;
            }) : null;
        } catch (Throwable) {
            $passkey = null;
        }

        return $passkey
            ? response()->json(['id' => $passkey->id, 'name' => $passkey->name], 201)
            : response()->json(['message' => 'The passkey could not be saved. Start again and follow your phone\'s steps.'], 422);
    }

    public function removePasskey(int $id): JsonResponse
    {
        $account = $this->me();
        $passkey = $account->passkeys()->whereKey($id)->firstOrFail();
        DB::transaction(function () use ($account, $passkey) {
            $passkey->delete();
            app(AuditLog::class)->record($account->actor(), 'member.passkey_removed', $account, ['passkey' => [$passkey->name, null]]);
        });

        return response()->json(['removed' => true]);
    }

    private function me(): MemberAccount
    {
        /** @var MemberAccount */
        return Auth::guard('member')->user();
    }
}
