<?php

namespace App\Http\Middleware;

use App\Http\Controllers\SignInController;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A person whose role asks for a second step, and who has none yet, may only set one up (and sign out) until they do;
 * someone whose password was set for them chooses their own first.
 */
final class EnsureTwoStep
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->session()->get(SignInController::NEEDS_SETUP)) {
            return response()->json(['message' => 'Set up two-step sign-in first: your role needs it.', 'must_set_up_two_step' => true], 403);
        }

        if ($request->user()?->must_change_password) {
            return response()->json(['message' => 'Choose a new password first: yours was set for you.', 'must_change_password' => true], 403);
        }

        return $next($request);
    }
}
