<?php

namespace App\Domain\Planning;

use App\Models\ChurchUnit;
use App\Models\Member;
use App\Models\ServicePlan;
use App\Models\ServicePlanItem;
use App\Models\ServiceTime;
use App\Models\Song;
use App\Models\User;
use App\Security\Authorizer;
use Carbon\CarbonImmutable;
use Throwable;
use ZionEX\Platform\Audit\Recorder;

/**
 * Service planning (part 5b): the plan for a service at an assembly, its order of service, and the song library.
 *  - events.manage at the assembly: plan its services and change their order of service.
 *  - events.view (or events.manage / events.checkin) there: read the plans.
 *  - Songs are the church's: anyone who plans services anywhere keeps the library; anyone who reads plans sees it.
 */
final class ServicePlans
{
    public function __construct(private readonly Recorder $recorder, private readonly Authorizer $authz) {}

    /** A plan for a regular service time on one of its days, or a one-off service (title and time given). */
    public function plan(User $by, ChurchUnit $at, string $on, ?ServiceTime $time, ?string $title, ?string $startsAt): ServicePlan
    {
        if ($at->church_id !== $by->church_id || $at->level !== 'assembly' || ! $at->is_active) {
            throw new PlanningException('Services are planned at an open assembly. Choose one.');
        }
        $this->mustManageAt($by, $at);
        $day = $this->day($on);
        if ($time) {
            if ($time->unit_id !== $at->id || ! $time->is_active) {
                throw new PlanningException('Choose one of this assembly\'s regular services.');
            }
            if ($day->dayOfWeek !== $time->weekday) {
                throw new PlanningException("{$time->name} is on ".ServiceTime::WEEKDAYS[$time->weekday].'s. Choose one of those days.');
            }
            if (ServicePlan::query()->where('service_time_id', $time->id)->whereDate('held_on', $day)->exists()) {
                throw new PlanningException("{$time->name} on {$day->format('j M')} already has a plan. Open it instead.");
            }
            [$title, $startsAt] = [$time->name, $time->starts_at];
        }
        $title = trim((string) $title);
        if ($title === '' || mb_strlen($title) > 100) {
            throw new PlanningException('Give the service a name of up to 100 characters.');
        }

        return $this->recorder->save($by->actor(), new ServicePlan(['church_id' => $by->church_id, 'unit_id' => $at->id, 'service_time_id' => $time?->id,
            'held_on' => $day->toDateString(), 'starts_at' => $this->time($startsAt), 'title' => $title, 'created_by' => $by->id]), 'service_plan.created');
    }

    /** @param array<string, mixed> $d title, starts_at, theme, readings, notes, status */
    public function update(User $by, ServicePlan $plan, array $d): ServicePlan
    {
        $this->mustManage($by, $plan);
        $title = trim((string) ($d['title'] ?? $plan->title));
        if ($title === '' || mb_strlen($title) > 100) {
            throw new PlanningException('Give the service a name of up to 100 characters.');
        }
        $status = $d['status'] ?? $plan->status;
        if (! in_array($status, ['draft', 'ready'], true)) {
            throw new PlanningException('A plan is a draft or ready.');
        }
        $plan->fill(['title' => $title, 'starts_at' => $this->time($d['starts_at'] ?? $plan->starts_at), 'status' => $status,
            'theme' => $this->text($d['theme'] ?? null, 200), 'readings' => $this->text($d['readings'] ?? null, 200), 'notes' => $this->text($d['notes'] ?? null, 3000)]);

        return $this->recorder->save($by->actor(), $plan, 'service_plan.updated');
    }

    /** A plan made by mistake goes, with its order of service; the audit trail keeps what it was. */
    public function remove(User $by, ServicePlan $plan, string $reason): void
    {
        $this->mustManage($by, $plan);
        $reason = trim($reason);
        if ($reason === '') {
            throw new PlanningException('Give a reason. It is kept in the audit trail.');
        }
        $this->recorder->transaction(function () use ($by, $plan, $reason) {
            $this->recorder->audit->recordRef($by->actor(), 'service_plan.removed', 'service_plan', $plan->id,
                ['title' => [$plan->title, null], 'held_on' => [$plan->held_on->toDateString(), null], 'items' => [$plan->items()->count(), null]], mb_substr($reason, 0, 255));
            $plan->delete();
        });
    }

    /** Start the order of service from an earlier plan (last week's, usually): only into an empty plan. */
    public function copyFrom(User $by, ServicePlan $plan, ServicePlan $from): ServicePlan
    {
        $this->mustManage($by, $plan);
        if ($from->church_id !== $plan->church_id || ! $this->mayView($by, $from) || $from->id === $plan->id) {
            throw new PlanningException('Choose another plan you may see.');
        }
        if ($plan->items()->exists()) {
            throw new PlanningException('This plan already has an order of service.');
        }

        return $this->recorder->transaction(function () use ($by, $plan, $from) {
            foreach ($from->items as $item) {
                $plan->items()->create($item->only('position', 'kind', 'title', 'song_id', 'member_id', 'led_by', 'minutes', 'notes'));
            }
            $this->recorder->audit->recordRef($by->actor(), 'service_plan.copied', 'service_plan', $plan->id,
                ['from' => [null, $from->id], 'items' => [null, $from->items->count()]]);

            return $plan;
        });
    }

    /** The latest earlier plan for the same regular service (or at the same assembly), to copy from. */
    public function previous(ServicePlan $plan): ?ServicePlan
    {
        return ServicePlan::query()->where('unit_id', $plan->unit_id)->whereKeyNot($plan->id)->whereDate('held_on', '<=', $plan->held_on)
            ->when($plan->service_time_id, fn ($q, $t) => $q->where('service_time_id', $t))->has('items')
            ->orderByDesc('held_on')->first();
    }

    /** @param array<string, mixed> $d kind, title, song_id, member_id, led_by, minutes, notes */
    public function addItem(User $by, ServicePlan $plan, array $d): ServicePlanItem
    {
        $this->mustManage($by, $plan);

        return $this->recorder->transaction(function () use ($by, $plan, $d) {
            ServicePlan::query()->whereKey($plan->id)->lockForUpdate()->first();
            $item = $plan->items()->create($this->item($plan, $d) + ['position' => (int) $plan->items()->max('position') + 1]);
            $this->touch($by, $plan, 'service_plan.item_added', $item);

            return $item;
        });
    }

    public function updateItem(User $by, ServicePlanItem $item, array $d): ServicePlanItem
    {
        $plan = $item->plan;
        $this->mustManage($by, $plan);

        return $this->recorder->transaction(function () use ($by, $plan, $item, $d) {
            $item->update($this->item($plan, $d));
            $this->touch($by, $plan, 'service_plan.item_changed', $item);

            return $item;
        });
    }

    public function removeItem(User $by, ServicePlanItem $item): void
    {
        $plan = $item->plan;
        $this->mustManage($by, $plan);
        $this->recorder->transaction(function () use ($by, $plan, $item) {
            $this->touch($by, $plan, 'service_plan.item_removed', $item);
            $item->delete();
            foreach ($plan->items()->get()->values() as $i => $rest) {
                $rest->update(['position' => $i + 1]);
            }
        });
    }

    /** Move a part one place up (-1) or down (+1). */
    public function move(User $by, ServicePlanItem $item, int $by1): void
    {
        $plan = $item->plan;
        $this->mustManage($by, $plan);
        $this->recorder->transaction(function () use ($plan, $item, $by1) {
            ServicePlan::query()->whereKey($plan->id)->lockForUpdate()->first();
            $other = $plan->items()->where('position', $item->position + ($by1 < 0 ? -1 : 1))->first();
            if ($other) {
                [$a, $b] = [$item->position, $other->position];
                $item->update(['position' => $b]);
                $other->update(['position' => $a]);
            }
        });
    }

    /** @param array<string, mixed> $d title, author, song_key, language, lyrics, notes, is_active */
    public function saveSong(User $by, ?Song $song, array $d): Song
    {
        if (! $this->mayKeepSongs($by) || ($song && $song->church_id !== $by->church_id)) {
            throw new PlanningException('You may not change the song library.');
        }
        $title = trim((string) ($d['title'] ?? ''));
        if ($title === '' || mb_strlen($title) > 150) {
            throw new PlanningException('Give the song\'s title, up to 150 characters.');
        }
        if (Song::query()->where('church_id', $by->church_id)->whereRaw('lower(title) = ?', [mb_strtolower($title)])
            ->when($song, fn ($q) => $q->whereKeyNot($song->id))->exists()) {
            throw new PlanningException("\"{$title}\" is already in the library.");
        }
        $song ??= new Song(['church_id' => $by->church_id]);
        $song->fill(['title' => $title, 'author' => $this->text($d['author'] ?? null, 150), 'song_key' => $this->text($d['song_key'] ?? null, 10),
            'language' => $this->text($d['language'] ?? null, 40), 'lyrics' => $this->text($d['lyrics'] ?? null, 20000),
            'notes' => $this->text($d['notes'] ?? null, 255), 'is_active' => (bool) ($d['is_active'] ?? true)]);

        return $this->recorder->save($by->actor(), $song, $song->exists ? 'song.updated' : 'song.added');
    }

    /** Assemblies whose plans the person may read. @return list<string> */
    public function readable(User $me): array
    {
        return array_values(array_unique([...$this->authz->reach($me, 'events.view'), ...$this->authz->reach($me, 'events.manage'),
            ...$this->authz->reach($me, 'events.checkin')]));
    }

    public function mayView(User $me, ServicePlan $plan): bool
    {
        return $plan->church_id === $me->church_id && in_array($plan->unit_id, $this->readable($me), true);
    }

    public function mayManage(User $me, ServicePlan $plan): bool
    {
        return $plan->church_id === $me->church_id && $this->authz->allows($me, 'events.manage', $plan->unit);
    }

    public function mayKeepSongs(User $me): bool
    {
        return $this->authz->holdsAnywhere($me, 'events.manage');
    }

    /** Each change to the order of service is one audit row (and one outbox event) on the plan. */
    private function touch(User $by, ServicePlan $plan, string $action, ServicePlanItem $item): void
    {
        $plan->touch();
        $this->recorder->audit->recordRef($by->actor(), $action, 'service_plan', $plan->id,
            ['item' => [null, "{$item->position}. ".(ServicePlanItem::KINDS[$item->kind] ?? $item->kind).": {$item->title}"]]);
        $this->recorder->outbox->publish($by->actor(), $plan, 'service_plan.changed');
    }

    /** @return array<string, mixed> */
    private function item(ServicePlan $plan, array $d): array
    {
        $kind = (string) ($d['kind'] ?? '');
        if (! isset(ServicePlanItem::KINDS[$kind])) {
            throw new PlanningException('Choose what this part is: a song, a prayer, a reading…');
        }
        $song = null;
        if ($d['song_id'] ?? null) {
            $song = Song::query()->where('church_id', $plan->church_id)->find($d['song_id']);
            if (! $song) {
                throw new PlanningException('Choose a song from the library.');
            }
        }
        $title = trim((string) ($d['title'] ?? '')) ?: ($song?->title ?? ServicePlanItem::KINDS[$kind]);
        if (mb_strlen($title) > 150) {
            throw new PlanningException('Keep the title under 150 characters.');
        }
        $member = null;
        if ($d['member_id'] ?? null) {
            $member = Member::query()->where('church_id', $plan->church_id)->where('status', 'active')->find($d['member_id']);
            if (! $member) {
                throw new PlanningException('Choose an active member to lead it.');
            }
        }
        $minutes = isset($d['minutes']) && $d['minutes'] !== '' && $d['minutes'] !== null ? (int) $d['minutes'] : null;
        if ($minutes !== null && ($minutes < 0 || $minutes > 600)) {
            throw new PlanningException('Give the minutes from 0 to 600, or leave them empty.');
        }

        return ['kind' => $kind, 'title' => $title, 'song_id' => $song?->id, 'member_id' => $member?->id,
            'led_by' => $member ? null : $this->text($d['led_by'] ?? null, 100), 'minutes' => $minutes, 'notes' => $this->text($d['notes'] ?? null, 255)];
    }

    private function day(string $on): CarbonImmutable
    {
        try {
            $day = CarbonImmutable::parse($on)->startOfDay();
        } catch (Throwable) {
            throw new PlanningException('That date does not look right.');
        }
        if ($day->lt(CarbonImmutable::today())) {
            throw new PlanningException('Plan a service from today on.');
        }
        if ($day->gt(CarbonImmutable::today()->addYear())) {
            throw new PlanningException('Plan up to a year ahead.');
        }

        return $day;
    }

    private function time(?string $t): ?string
    {
        $t = trim((string) $t);
        if ($t !== '' && ! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t)) {
            throw new PlanningException('Give the starting time as hours and minutes, such as 08:30.');
        }

        return $t ?: null;
    }

    private function text(mixed $v, int $max): ?string
    {
        $v = trim((string) $v);
        if (mb_strlen($v) > $max) {
            throw new PlanningException("Keep it under {$max} characters.");
        }

        return $v === '' ? null : $v;
    }

    private function mustManage(User $by, ServicePlan $plan): void
    {
        if (! $this->mayManage($by, $plan)) {
            throw new PlanningException('You may not change this plan.');
        }
    }

    private function mustManageAt(User $by, ChurchUnit $at): void
    {
        if (! $this->authz->allows($by, 'events.manage', $at)) {
            throw new PlanningException('You may not plan services here.');
        }
    }
}
