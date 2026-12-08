<?php

namespace App\Http\Controllers\Api;

use App\Domain\Licensing\Licence;
use App\Security\Authorizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The licence: a short state for everyone's banner; the details and key entry for licence managers. */
final class LicenceController
{
    use Concerns;

    public function show(Request $request, Licence $licence, Authorizer $authz): JsonResponse
    {
        $s = $licence->status();
        $short = ['state' => $s['state'], 'read_only' => $s['read_only'], 'message' => $s['message'], 'days_left' => $s['days_left']];
        if (! $authz->allows($this->me($request), 'licence.manage')) {
            return response()->json($short);
        }

        return response()->json($short + [
            'license_id' => $s['short'], 'customer' => $s['customer'], 'expires_at' => $s['expires_at'], 'limits' => $s['limits'],
            'extras' => collect(config('ecclesia.paid_extras'))->map(fn ($name, $key) => ['key' => $key, 'name' => $name, 'on' => $licence->hasExtra($key)])->values(),
            'installation_code' => Licence::installationCode(), 'vendor' => config('ecclesia.vendor'), 'vendor_contact' => config('ecclesia.vendor_contact'),
        ]);
    }

    public function activate(Request $request, Licence $licence): JsonResponse
    {
        $this->must($request, 'licence.manage');
        $data = $request->validate(['key' => 'required|string|max:8000']);
        $licence->activate($this->me($request)->actor(), $data['key']);

        return $this->show($request, $licence, app(Authorizer::class));
    }
}
