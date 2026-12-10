<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use ZionEX\Platform\Audit\AuditLog;

/**
 * Signs out the accounts that can do the most (SyncLytics support, IT administrator) after a quiet spell, as the
 * ZionEX Suite does. The screens send X-Zx-Input-Age: seconds since the person last clicked or typed, so the bell's
 * own background checks never keep a forgotten session alive. A request without it (a file download) is judged by
 * the last input the session saw.
 */
final class SignOutWhenIdle
{
    public const MINUTES = 15;

    private const LAST_INPUT = 'zx_last_input_at';

    /** Minutes without a click or key before this person is signed out; 0 = never. */
    public static function limitFor(User $user): int
    {
        $held = $user->roleAssignments()->whereHas('role', fn ($q) => $q->whereIn('key', ['support', 'it_admin']))->exists();

        return $held ? self::MINUTES : 0;
    }

    public function handle(Request $request, Closure $next): Response
    {
        /** @var User|null $user */
        $user = $request->user();
        if (! $user || ! $request->hasSession() || ($limit = self::limitFor($user)) === 0) {
            return $next($request);
        }

        $session = $request->session();
        $age = $request->header('X-Zx-Input-Age');
        $lastInput = is_numeric($age) && $age >= 0 ? now()->getTimestamp() - (int) $age : null;
        $known = $session->get(self::LAST_INPUT);
        // The newest input either side has seen counts; a client can't push the clock back past what the server saw.
        $lastInput = max($lastInput ?? 0, is_int($known) ? $known : 0) ?: now()->getTimestamp();

        if (now()->getTimestamp() - $lastInput > $limit * 60) {
            DB::transaction(fn () => app(AuditLog::class)->record($user->actor(), 'auth.signed_out_idle', $user));
            Auth::guard('web')->logout();
            $session->invalidate();
            $session->regenerateToken();

            return response()->json(['message' => "You were signed out after {$limit} minutes without use. Sign in again to carry on.",
                'signed_out_idle' => true], 401);
        }

        $session->put(self::LAST_INPUT, $lastInput);

        return $next($request);
    }
}
