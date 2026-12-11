<?php

namespace App\Http\Controllers\MemberApp;

use App\Domain\Messages\Messaging;
use App\Models\Church;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The member app's page, its install details (with the church's own name) and its service worker (part 11a). The
 * page loads even when the app is not licensed, so it can say so plainly; everything it asks for is shut then.
 */
final class MemberAppPageController
{
    public function page(): BinaryFileResponse
    {
        $page = public_path('app-build/my.html');
        abort_unless(is_file($page), 503, 'The member app screens are not built yet: run "npm run build" in the web folder.');

        return response()->file($page, ['Cache-Control' => 'no-cache', 'Content-Type' => 'text/html; charset=UTF-8']);
    }

    /** Served from /my/ so it looks after /my/ only (the back office has none). */
    public function worker(): BinaryFileResponse
    {
        $file = public_path('app-build/my-sw.js');
        abort_unless(is_file($file), 404);

        return response()->file($file, ['Cache-Control' => 'no-cache', 'Content-Type' => 'text/javascript; charset=UTF-8']);
    }

    public function manifest(): JsonResponse
    {
        $church = Church::query()->first();
        $name = $church?->name ?: 'Church';

        return response()->json([
            'name' => $name, 'short_name' => $church?->short_name ?: mb_substr($name, 0, 12), 'description' => "{$name}: the member app. Powered by ZionEX Zoe.",
            'id' => '/my/', 'start_url' => '/my/', 'scope' => '/my/', 'display' => 'standalone',
            'background_color' => '#4C0519', 'theme_color' => '#4C0519', 'categories' => ['lifestyle', 'social'],
            'icons' => [
                ['src' => '/app-build/icon-192.png', 'sizes' => '192x192', 'type' => 'image/png'],
                ['src' => '/app-build/icon-512.png', 'sizes' => '512x512', 'type' => 'image/png'],
                ['src' => '/app-build/icon-maskable-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
            ],
        ], 200, ['Content-Type' => 'application/manifest+json', 'Cache-Control' => 'no-cache']);
    }

    /** What the sign-in page shows: the church, and whether codes can come by SMS. Shut unless licensed (MemberAppOpen). */
    public function info(Messaging $messaging): JsonResponse
    {
        $church = Church::query()->firstOrFail();

        return response()->json(['name' => $church->name, 'short_name' => $church->short_name, 'has_logo' => (bool) $church->logo_path,
            'sms' => (bool) $messaging->settings($church->id)->sms_provider]);
    }
}
