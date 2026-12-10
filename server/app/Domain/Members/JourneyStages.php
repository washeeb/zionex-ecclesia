<?php

namespace App\Domain\Members;

use App\Models\Church;
use App\Models\JourneyStage;
use App\Models\Member;
use App\Models\User;
use App\Security\Authorizer;
use ZionEX\Platform\Audit\Actor;
use ZionEX\Platform\Audit\Recorder;

/**
 * The member journey (owner decision 2026-12-10): Zoe starts every church with six stages, which it may rename; it
 * adds its own (confirmed, ordained…) and puts them in order. Starting stages keep their key, so reports and
 * segments can rely on "member" or "baptised" whatever the church calls them. Stages close, never delete.
 */
final class JourneyStages
{
    /** key, name: in journey order. */
    public const STARTING = [['first_timer', 'First-timer'], ['visitor', 'Visitor'], ['regular', 'Regular attender'], ['member', 'Member'],
        ['baptised', 'Baptised'], ['worker', 'Worker']];

    public function __construct(private readonly Recorder $recorder, private readonly Authorizer $authz) {}

    /** At install: the starting stages a church does not have yet. */
    public function seed(Actor $actor, Church $church): void
    {
        foreach (self::STARTING as $i => [$key, $name]) {
            if (! JourneyStage::query()->where('church_id', $church->id)->where('key', $key)->exists()) {
                $this->recorder->save($actor, new JourneyStage(['church_id' => $church->id, 'key' => $key, 'name' => $name, 'position' => $i + 1]), 'journey_stage.created');
            }
        }
    }

    public function add(User $by, string $name): JourneyStage
    {
        $this->must($by);
        $name = $this->name($by, $name);
        $last = (int) JourneyStage::query()->where('church_id', $by->church_id)->max('position');

        return $this->recorder->save($by->actor(), new JourneyStage(['church_id' => $by->church_id, 'name' => $name, 'position' => $last + 1]), 'journey_stage.created');
    }

    public function rename(User $by, JourneyStage $stage, string $name): JourneyStage
    {
        $this->must($by);
        $stage->name = $this->name($by, $name, $stage);

        return $this->recorder->save($by->actor(), $stage, 'journey_stage.renamed');
    }

    /** Put the stages in this order (every stage of the church, each once). */
    public function order(User $by, array $ids): void
    {
        $this->must($by);
        $stages = JourneyStage::query()->where('church_id', $by->church_id)->get()->keyBy('id');
        if (count($ids) !== $stages->count() || array_diff($ids, $stages->keys()->all()) !== []) {
            throw new MemberException('List every stage once to put them in order.');
        }
        $this->recorder->transaction(function () use ($by, $ids, $stages) {
            foreach (array_values($ids) as $i => $id) {
                $stage = $stages[$id];
                $stage->position = $i + 1;
                $this->recorder->save($by->actor(), $stage, 'journey_stage.moved');
            }
        });
    }

    /** Close a stage: nobody new is put in it. People already there stay until they are moved on. */
    public function close(User $by, JourneyStage $stage, string $reason): JourneyStage
    {
        $this->must($by);
        if (JourneyStage::query()->where('church_id', $by->church_id)->where('is_active', true)->count() <= 1) {
            throw new MemberException('The church needs at least one open stage.');
        }
        $stage->is_active = false;

        return $this->recorder->save($by->actor(), $stage, 'journey_stage.closed', $reason);
    }

    public function reopen(User $by, JourneyStage $stage): JourneyStage
    {
        $this->must($by);
        $stage->is_active = true;

        return $this->recorder->save($by->actor(), $stage, 'journey_stage.reopened');
    }

    /** How many active members are at each stage. @return array<string, int> */
    public static function counts(string $churchId): array
    {
        return Member::query()->where('church_id', $churchId)->where('status', 'active')->selectRaw('journey_stage_id, count(*) as n')
            ->groupBy('journey_stage_id')->pluck('n', 'journey_stage_id')->map(fn ($n) => (int) $n)->all();
    }

    /** Stages are the church's settings: changed by someone who manages members church-wide. */
    private function must(User $by): void
    {
        if (! $this->authz->allows($by, 'members.manage')) {
            throw new MemberException('Only someone who manages members for the whole church can change the journey.');
        }
    }

    private function name(User $by, string $name, ?JourneyStage $except = null): string
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 60) {
            throw new MemberException('Give the stage a name of up to 60 characters.');
        }
        if (JourneyStage::query()->where('church_id', $by->church_id)->whereRaw('lower(name) = ?', [mb_strtolower($name)])
            ->when($except, fn ($q) => $q->where('id', '!=', $except->id))->exists()) {
            throw new MemberException("There is already a stage called {$name}.");
        }

        return $name;
    }
}
