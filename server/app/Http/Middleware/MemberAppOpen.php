<?php

namespace App\Http\Middleware;

use App\Domain\Licensing\Licence;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * The member app (part 11) is a paid extra: closed unless the licence names it. A signed-in member whose record has
 * since been closed (moved away, died, left, erased) is signed out.
 */
final class MemberAppOpen
{
    public function __construct(private readonly Licence $licence) {}

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($this->licence->hasExtra('member_app'), 404);
        $account = Auth::guard('member')->user();
        // Read fresh each time: a record closed a minute ago closes the app now.
        if ($account && $account->member()->value('status') !== 'active') {
            Auth::guard('member')->logout();

            return response()->json(['message' => 'Your church record is closed, so the member app is not open to you. Speak to the church office.'], 401);
        }

        return $next($request);
    }
}
