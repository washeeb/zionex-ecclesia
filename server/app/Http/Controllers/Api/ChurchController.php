<?php

namespace App\Http\Controllers\Api;

use App\Domain\Church\ChurchDetails;
use App\Domain\Licensing\Licence;
use App\Models\Church;
use App\Models\ChurchUnit;
use App\Models\Department;
use App\Models\Role;
use App\Security\Authorizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use ZionEX\Platform\Identity\TwoStep;

/** The church's details and logo, and the first-run set-up (wizard). */
final class ChurchController
{
    use Concerns;

    public function show(Request $request): JsonResponse
    {
        return response()->json($this->present(Church::query()->findOrFail($this->me($request)->church_id)));
    }

    public function update(Request $request, ChurchDetails $details): JsonResponse
    {
        $data = $request->validate([
            'name' => 'sometimes|required|string|max:150', 'short_name' => 'nullable|string|max:40', 'code' => 'sometimes|required|string|max:8', 'address' => 'nullable|string|max:255',
            'phone' => 'nullable|string|max:30', 'email' => 'nullable|email|max:255', 'website' => 'nullable|url|max:255',
            'currency' => 'sometimes|required|string|size:3', 'timezone' => 'sometimes|required|timezone:all',
            'uses_areas' => 'sometimes|boolean', 'uses_districts' => 'sometimes|boolean',
        ]);

        return response()->json($this->present($details->update($this->me($request), $data)));
    }

    public function logo(Request $request, ChurchDetails $details): JsonResponse
    {
        $request->validate(['logo' => 'required|file|max:1024']);

        return response()->json($this->present($details->setLogo($this->me($request), $request->file('logo'))));
    }

    public function removeLogo(Request $request, ChurchDetails $details): JsonResponse
    {
        return response()->json($this->present($details->removeLogo($this->me($request))));
    }

    /** The logo, for the sign-in page too (no sign-in needed: it is shown to everyone who opens the app). */
    public function logoFile(): Response
    {
        $path = Church::query()->value('logo_path');
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, null, ['Cache-Control' => 'public, max-age=300', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** What the sign-in page shows before anyone signs in. */
    public function publicInfo(): JsonResponse
    {
        $church = Church::query()->first();

        return response()->json(['installed' => $church !== null, 'name' => $church?->name, 'short_name' => $church?->short_name,
            'has_logo' => (bool) $church?->logo_path, 'product' => config('zoe.name')]);
    }

    /** The wizard's steps and whether each is done. Only the super admin and owners run it. */
    public function setup(Request $request, Authorizer $authz, Licence $licence): JsonResponse
    {
        $me = $this->me($request);
        abort_unless($authz->rank($me) >= 80, 403, 'Only the super admin or an owner runs the set-up.');
        $church = Church::query()->findOrFail($me->church_id);

        return response()->json([
            'completed_at' => $church->setup_completed_at,
            'steps' => [
                'licence' => ! $licence->status()['read_only'],
                'details' => $church->name !== '' && ($church->phone || $church->email || $church->address),
                'structure' => ChurchUnit::query()->where('church_id', $church->id)->where('level', 'assembly')->exists(),
                'departments' => Department::query()->where('church_id', $church->id)->exists(),
                'roles' => Role::query()->where('church_id', $church->id)->where('is_system', true)->where('version', '>', 1)->exists(),
                'second_step' => TwoStep::has($me) || $me->passkeys()->exists(),
            ],
        ]);
    }

    public function finishSetup(Request $request, ChurchDetails $details): JsonResponse
    {
        return response()->json($this->present($details->finishSetup($this->me($request))));
    }

    /** Send a test e-mail to oneself, so sign-in codes are known to arrive. */
    public function testEmail(Request $request): JsonResponse
    {
        $this->must($request, 'church.manage');
        $to = $this->me($request)->email;
        try {
            Mail::raw('This is a test from '.config('zoe.name').'. E-mail works: sign-in codes and messages will arrive.',
                fn ($m) => $m->to($to)->subject(config('zoe.name').' test e-mail'));
        } catch (Throwable $e) {
            return response()->json(['message' => 'The e-mail could not be sent. Check the mail settings on the server (MAIL_ in .env). '.$e->getMessage()], 422);
        }

        return response()->json(['sent_to' => $to]);
    }

    private function present(Church $church): array
    {
        return $church->only(['id', 'name', 'short_name', 'code', 'address', 'phone', 'email', 'website', 'currency', 'timezone', 'uses_areas', 'uses_districts',
            'setup_completed_at']) + ['has_logo' => (bool) $church->logo_path, 'levels' => config('zoe.levels')];
    }
}
