<?php

namespace App\Http\Controllers\Api;

use App\Domain\Members\JourneyStages;
use App\Models\JourneyStage;
use App\Security\Authorizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The member journey's stages: the church renames, adds, orders and closes them. */
final class JourneyStageController
{
    use Concerns;

    public function index(Request $request): JsonResponse
    {
        $me = $this->me($request);
        abort_unless(app(Authorizer::class)->holdsAnywhere($me, 'members.view'), 403, 'You may not see members.');
        $counts = JourneyStages::counts($me->church_id);

        return response()->json(JourneyStage::query()->where('church_id', $me->church_id)->orderBy('position')->get()
            ->map(fn (JourneyStage $s) => ['id' => $s->id, 'key' => $s->key, 'name' => $s->name, 'position' => $s->position, 'is_active' => $s->is_active,
                'is_starting' => $s->key !== null, 'members' => $counts[$s->id] ?? 0]));
    }

    public function store(Request $request, JourneyStages $stages): JsonResponse
    {
        $stages->add($this->me($request), $request->validate(['name' => 'required|string|max:60'])['name']);

        return $this->index($request)->setStatusCode(201);
    }

    public function update(Request $request, JourneyStages $stages, string $id): JsonResponse
    {
        $stages->rename($this->me($request), $this->stage($request, $id), $request->validate(['name' => 'required|string|max:60'])['name']);

        return $this->index($request);
    }

    public function order(Request $request, JourneyStages $stages): JsonResponse
    {
        $stages->order($this->me($request), $request->validate(['ids' => 'required|array', 'ids.*' => 'uuid'])['ids']);

        return $this->index($request);
    }

    public function close(Request $request, JourneyStages $stages, string $id): JsonResponse
    {
        $stages->close($this->me($request), $this->stage($request, $id), $request->validate(['reason' => 'required|string|max:255'])['reason']);

        return $this->index($request);
    }

    public function reopen(Request $request, JourneyStages $stages, string $id): JsonResponse
    {
        $stages->reopen($this->me($request), $this->stage($request, $id));

        return $this->index($request);
    }

    private function stage(Request $request, string $id): JourneyStage
    {
        return JourneyStage::query()->where('church_id', $this->me($request)->church_id)->findOrFail($id);
    }
}
