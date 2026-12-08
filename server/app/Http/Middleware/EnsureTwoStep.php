<?php

namespace App\Http\Middleware;

use App\Http\Controllers\SignInController;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A person whose role asks for a second step, and who has none yet, may only set one up (and sign out) until they do.
 */
final class EnsureTwoStep
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->session()->get(SignInController::NEEDS_SETUP)) {
            return response()->json(['message' => 'Set up two-step sign-in first: your role needs it.', 'must_set_up_two_step' => true], 403);
        }

        return $next($request);
    }
}
