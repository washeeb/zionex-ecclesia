<?php

namespace App\Http\Controllers\Api;

use App\Domain\Support\ProblemReports;
use App\Http\Middleware\SignOutWhenIdle;
use App\Office\OfficeMenu;
use App\Office\Portal;
use App\Office\Preferences;
use App\Office\Search;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The ZionEX back office's frame for Zoe: the menu, the person's own settings (look, light or dark, favourites,
 * portal), the Church Portal and to-do, the search box, and Report a problem.
 */
final class OfficeController
{
    use Concerns;

    public function shell(Request $request, OfficeMenu $menu, Preferences $prefs, Portal $portal, ProblemReports $problems): JsonResponse
    {
        $me = $this->me($request);
        $church = $me->church;
        $todo = collect($portal->reminders($me))->where('url', '!=', '/')->sum(fn ($r) => $r['count'] > 0 ? 1 : 0);

        return response()->json([
            'church' => ['name' => $church->name, 'short_name' => $church->short_name, 'code' => $church->code, 'has_logo' => (bool) $church->logo_path],
            'menu' => $menu->for($me),
            'prefs' => $prefs->of($me),
            'todo' => ['count' => $todo, 'url' => '/todo'],
            'can_let_support_connect' => $problems->canLetSupportConnect($me),
            'idle_minutes' => $this->idleMinutes($request),
        ]);
    }

    public function prefs(Request $request, Preferences $prefs): JsonResponse
    {
        return response()->json($prefs->set($this->me($request), $request->only(['look', 'appearance', 'portal'])));
    }

    public function favourite(Request $request, Preferences $prefs): JsonResponse
    {
        $data = $request->validate(['url' => 'required|string', 'label' => 'required|string']);

        return response()->json($prefs->toggleFavourite($this->me($request), $data['url'], $data['label']));
    }

    public function portal(Request $request, Portal $portal): JsonResponse
    {
        $me = $this->me($request);

        return response()->json(['reminders' => $portal->reminders($me), 'figures' => $portal->figures($me)]);
    }

    public function search(Request $request, Search $search): JsonResponse
    {
        $data = $request->validate(['q' => 'required|string|max:100']);

        return response()->json(['results' => $search->find($this->me($request), $data['q'])]);
    }

    public function reportProblem(Request $request, ProblemReports $problems): JsonResponse
    {
        $data = $request->validate([
            'message' => 'required|string|max:5000', 'page' => 'nullable|string|max:500', 'browser' => 'nullable|string|max:500',
            'screenshot' => 'nullable|file|mimes:png,jpg,jpeg,webp|max:5120', 'let_support_connect' => 'nullable|boolean',
        ]);
        $result = $problems->report($this->me($request), $data['message'], $data['page'] ?? null, $data['browser'] ?? null,
            $request->file('screenshot'), (bool) ($data['let_support_connect'] ?? false));

        return response()->json(['id' => $result['report']->id, 'message' => $result['message']], 201);
    }

    /** Minutes without a click or key before this person is signed out; 0 = never (only support and IT are). */
    private function idleMinutes(Request $request): int
    {
        return SignOutWhenIdle::limitFor($this->me($request));
    }
}
