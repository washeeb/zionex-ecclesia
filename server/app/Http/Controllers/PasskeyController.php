<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Spatie\LaravelPasskeys\Actions\GeneratePasskeyRegisterOptionsAction;
use Spatie\LaravelPasskeys\Actions\StorePasskeyAction;
use Spatie\LaravelPasskeys\Support\Config;
use Throwable;
use ZionEX\Platform\Audit\AuditLog;

/** A person's own passkeys: list, add (two calls: the options, then the device's answer) and remove. */
final class PasskeyController
{
    private const OPTIONS = 'passkey-registration-options';

    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json($user->passkeys()->orderBy('created_at')->get(['id', 'name', 'last_used_at', 'created_at']));
    }

    public function options(Request $request): JsonResponse
    {
        $options = Config::getAction('generate_passkey_register_options', GeneratePasskeyRegisterOptionsAction::class)->execute($request->user());
        $request->session()->put(self::OPTIONS, $options);

        return response()->json(json_decode($options, true));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => 'required|string|max:100', 'passkey' => 'required|json']);
        /** @var User $user */
        $user = $request->user();
        $options = $request->session()->pull(self::OPTIONS);
        try {
            $passkey = $options ? DB::transaction(function () use ($user, $data, $options, $request) {
                $passkey = Config::getAction('store_passkey', StorePasskeyAction::class)
                    ->execute($user, $data['passkey'], $options, $request->getHost(), ['name' => trim($data['name'])]);
                app(AuditLog::class)->record($user->actor(), 'auth.passkey_added', $user, ['passkey' => [null, $passkey->name]]);

                return $passkey;
            }) : null;
        } catch (Throwable) {
            $passkey = null;
        }
        if (! $passkey) {
            return response()->json(['message' => 'The passkey could not be saved. Start again and follow the device\'s steps.'], 422);
        }
        $request->session()->forget(SignInController::NEEDS_SETUP);

        return response()->json(['id' => $passkey->id, 'name' => $passkey->name], 201);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $passkey = $user->passkeys()->whereKey($id)->firstOrFail();
        DB::transaction(function () use ($user, $passkey) {
            app(AuditLog::class)->record($user->actor(), 'auth.passkey_removed', $user, ['passkey' => [$passkey->name, null]]);
            $passkey->delete();
        });

        return response()->json(['removed' => true]);
    }
}
