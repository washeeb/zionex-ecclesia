<?php

namespace App\Http\Controllers\Api;

use App\Domain\Licensing\CheckIn;
use App\Domain\Licensing\Licence;
use App\Domain\Licensing\ReleaseManifest;
use App\Security\Authorizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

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
            'extras' => collect(config('zoe.paid_extras'))->map(fn ($name, $key) => ['key' => $key, 'name' => $name, 'on' => $licence->hasExtra($key)])->values(),
            'installation_code' => Licence::installationCode(), 'vendor' => config('zoe.vendor'), 'vendor_contact' => config('zoe.vendor_contact'),
            'version' => ReleaseManifest::version(), 'build_id' => ReleaseManifest::check()['build_id'], 'update' => CheckIn::update(),
            'last_checkin_at' => ($at = DB::table('licenses')->where('is_current', true)->value('last_checkin_at')) ? Carbon::parse($at)->toIso8601String() : null, 'checks_in' => $s['checkin_url'] !== null,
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
