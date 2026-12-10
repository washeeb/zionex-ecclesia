<?php

namespace App\Domain\Planning;

use App\Models\ChurchUnit;
use App\Models\Department;
use App\Models\DepartmentMember;
use App\Models\Member;
use App\Models\Rota;
use App\Models\RotaSlot;
use App\Models\ServiceTime;
use App\Models\User;
use App\Security\Authorizer;
use App\Security\Scope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Throwable;
use ZionEX\Platform\Audit\Recorder;

/**
 * Ministry rotas (part 5b): a duty at an assembly, its team, and who serves on which day.
 *  - events.manage at the assembly keeps its rotas; for a department's rota, events.manage for that department there
 *    is enough (the department's head keeps their own rotas).
 *  - events.view there (or for the department) reads them.
 * Members are told by the communication part (6); here the rota is kept and printed.
 */
final class Rotas
{
    public function __construct(private readonly Recorder $recorder, private readonly Authorizer $authz) {}

    public function add(User $by, ChurchUnit $at, ?Department $department, string $name, ?int $weekday, int $perDay): Rota
    {
        if ($at->church_id !== $by->church_id || $at->level !== 'assembly' || ! $at->is_active) {
            throw new PlanningException('Rotas are kept at an open assembly. Choose one.');
        }
        if ($department && ($department->church_id !== $by->church_id || ! $department->is_active)) {
            throw new PlanningException('Choose an open department.');
        }
        if (! $this->authz->allows($by, 'events.manage', $department ? Scope::department($at, $department) : $at)) {
            throw new PlanningException('You may not keep rotas here.');
        }

        return $this->recorder->save($by->actor(), new Rota(['church_id' => $by->church_id, 'unit_id' => $at->id, 'department_id' => $department?->id]
            + $this->details($at, $name, $weekday, $perDay)), 'rota.added');
    }

    public function update(User $by, Rota $rota, string $name, ?int $weekday, int $perDay, bool $active): Rota
    {
        $this->mustManage($by, $rota);
        $rota->fill($this->details($rota->unit, $name, $weekday, $perDay, $rota) + ['is_active' => $active]);

        return $this->recorder->save($by->actor(), $rota, 'rota.updated');
    }

    /** @param list<Member> $members Put people on the team: active members of the rota's assembly. */
    public function addToTeam(User $by, Rota $rota, array $members): int
    {
        $this->mustManage($by, $rota);
        foreach ($members as $m) {
            if ($m->church_id !== $rota->church_id || $m->status !== 'active' || $m->unit_id !== $rota->unit_id) {
                throw new PlanningException("{$m->name()} is not an active member of {$rota->unit->name}.");
            }
        }
        $new = array_values(array_diff(array_map(fn (Member $m) => $m->id, $members), $rota->team()->pluck('members.id')->all()));
        if ($new === []) {
            return 0;
        }

        return $this->recorder->transaction(function () use ($by, $rota, $new) {
            $rota->team()->attach(collect($new)->mapWithKeys(fn ($id) => [$id => ['id' => (string) Str::uuid7()]])->all());
            $this->recorder->audit->recordRef($by->actor(), 'rota.team_added', 'rota', $rota->id, ['members' => [null, $new]]);

            return count($new);
        });
    }

    /** Everyone serving in the rota's department at its assembly joins the team. */
    public function teamFromDepartment(User $by, Rota $rota): int
    {
        if (! $rota->department_id) {
            throw new PlanningException('This rota is not a department\'s.');
        }
        $ids = DepartmentMember::query()->where('department_id', $rota->department_id)->where('unit_id', $rota->unit_id)->whereNull('left_on')->pluck('member_id');

        return $this->addToTeam($by, $rota, Member::query()->whereIn('id', $ids)->where('status', 'active')->get()->all());
    }

    /** Off the team; the days they are already down for stay until changed. */
    public function removeFromTeam(User $by, Rota $rota, Member $member): void
    {
        $this->mustManage($by, $rota);
        $this->recorder->transaction(function () use ($by, $rota, $member) {
            if ($rota->team()->detach($member->id) > 0) {
                $this->recorder->audit->recordRef($by->actor(), 'rota.team_removed', 'rota', $rota->id, ['members' => [[$member->id], null]]);
            }
        });
    }

    /** Put someone down to serve on a day. They may be on the team or not (a stand-in). */
    public function assign(User $by, Rota $rota, Member $member, string $on, ?string $duty): RotaSlot
    {
        $this->mustManage($by, $rota);
        if (! $rota->is_active) {
            throw new PlanningException('This rota is closed.');
        }
        if ($member->church_id !== $rota->church_id || $member->status !== 'active') {
            throw new PlanningException('Choose an active member.');
        }
        $day = $this->day($on);
        if ($rota->slots()->whereDate('on', $day)->where('member_id', $member->id)->exists()) {
            throw new PlanningException("{$member->name()} is already down for {$day->format('j M')}.");
        }
        $duty = trim((string) $duty);
        if (mb_strlen($duty) > 60) {
            throw new PlanningException('Keep the duty under 60 characters.');
        }

        return $this->recorder->save($by->actor(), new RotaSlot(['church_id' => $rota->church_id, 'rota_id' => $rota->id, 'on' => $day->toDateString(),
            'member_id' => $member->id, 'duty' => $duty ?: null, 'assigned_by' => $by->id]), 'rota_slot.assigned');
    }

    /**
     * Fill the rota's days for the coming weeks, in turn from the team: on each of the rota's weekdays from $from, up
     * to its number of people a day, those who served least on this rota (and longest ago) first. Someone already on
     * another rota at the assembly that day is skipped. @return int how many were put down
     */
    public function fill(User $by, Rota $rota, string $from, int $weeks): int
    {
        $this->mustManage($by, $rota);
        if ($rota->weekday === null) {
            throw new PlanningException('Give the rota its day of the week first.');
        }
        if ($weeks < 1 || $weeks > 26) {
            throw new PlanningException('Fill from 1 to 26 weeks at a time.');
        }
        $team = $rota->team()->where('status', 'active')->get();
        if ($team->isEmpty()) {
            throw new PlanningException('Put people on the team first.');
        }
        $start = $this->day($from);
        $first = $start->dayOfWeek === $rota->weekday ? $start : $start->next($rota->weekday);

        return $this->recorder->transaction(function () use ($by, $rota, $team, $first, $weeks) {
            Rota::query()->whereKey($rota->id)->lockForUpdate()->first();
            $served = $rota->slots()->where('status', '!=', 'declined')->selectRaw('member_id, count(*) as n, max("on") as last')->groupBy('member_id')->get()->keyBy('member_id');
            $count = 0;
            for ($w = 0; $w < $weeks; $w++) {
                $day = $first->addWeeks($w)->toDateString();
                $taken = $rota->slots()->whereDate('on', $day)->pluck('status', 'member_id');
                $need = $rota->per_day - $taken->filter(fn ($s) => $s !== 'declined')->count();
                if ($need <= 0) {
                    continue;
                }
                $busy = RotaSlot::query()->whereDate('on', $day)->where('status', '!=', 'declined')
                    ->whereHas('rota', fn ($r) => $r->where('unit_id', $rota->unit_id))->pluck('member_id')->all();
                $pick = $team->reject(fn (Member $m) => $taken->has($m->id) || in_array($m->id, $busy, true))
                    ->sortBy(fn (Member $m) => sprintf('%06d|%s|%s', $served[$m->id]->n ?? 0, $served[$m->id]->last ?? '0000-00-00', $m->name()))
                    ->take($need);
                foreach ($pick as $m) {
                    $this->recorder->save($by->actor(), new RotaSlot(['church_id' => $rota->church_id, 'rota_id' => $rota->id, 'on' => $day,
                        'member_id' => $m->id, 'assigned_by' => $by->id]), 'rota_slot.assigned');
                    $served[$m->id] = (object) ['n' => ($served[$m->id]->n ?? 0) + 1, 'last' => $day];
                    $count++;
                }
            }

            return $count;
        });
    }

    public function setStatus(User $by, RotaSlot $slot, string $status): RotaSlot
    {
        $this->mustManage($by, $slot->rota);
        if (! isset(RotaSlot::STATUSES[$status])) {
            throw new PlanningException('Say whether they were asked, confirmed, or cannot come.');
        }
        $slot->status = $status;

        return $this->recorder->save($by->actor(), $slot, 'rota_slot.'.$status);
    }

    public function remove(User $by, RotaSlot $slot): void
    {
        $this->mustManage($by, $slot->rota);
        $this->recorder->transaction(function () use ($by, $slot) {
            $this->recorder->audit->recordRef($by->actor(), 'rota_slot.removed', 'rota_slot', $slot->id,
                ['member_id' => [$slot->member_id, null], 'on' => [$slot->on->toDateString(), null], 'rota_id' => [$slot->rota_id, null]]);
            $slot->delete();
        });
    }

    public function scopeOf(Rota $rota): ChurchUnit|Scope
    {
        return $rota->department ? Scope::department($rota->unit, $rota->department) : $rota->unit;
    }

    public function mayManage(User $me, Rota $rota): bool
    {
        return $rota->church_id === $me->church_id && $this->authz->allows($me, 'events.manage', $this->scopeOf($rota));
    }

    public function mayView(User $me, Rota $rota): bool
    {
        $at = $this->scopeOf($rota);

        return $rota->church_id === $me->church_id && ($this->authz->allows($me, 'events.view', $at) || $this->authz->allows($me, 'events.manage', $at)
            || $this->authz->allows($me, 'events.checkin', $at));
    }

    /** @return array<string, mixed> */
    private function details(ChurchUnit $at, string $name, ?int $weekday, int $perDay, ?Rota $self = null): array
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100) {
            throw new PlanningException('Give the rota a name (Ushers, Sound desk, Worship team…).');
        }
        if (Rota::query()->where('unit_id', $at->id)->whereRaw('lower(name) = ?', [mb_strtolower($name)])->when($self, fn ($q) => $q->whereKeyNot($self->id))->exists()) {
            throw new PlanningException("{$at->name} already has a rota called {$name}.");
        }
        if ($weekday !== null && ($weekday < 0 || $weekday > 6)) {
            throw new PlanningException('Choose a day of the week, or none.');
        }
        if ($perDay < 1 || $perDay > 50) {
            throw new PlanningException('Give how many people serve each time, from 1 to 50.');
        }

        return ['name' => $name, 'weekday' => $weekday, 'per_day' => $perDay];
    }

    private function day(string $on): CarbonImmutable
    {
        try {
            $day = CarbonImmutable::parse($on)->startOfDay();
        } catch (Throwable) {
            throw new PlanningException('That date does not look right.');
        }
        if ($day->lt(CarbonImmutable::today())) {
            throw new PlanningException('Put people down from today on.');
        }
        if ($day->gt(CarbonImmutable::today()->addYear())) {
            throw new PlanningException('Put people down up to a year ahead.');
        }

        return $day;
    }

    private function mustManage(User $by, Rota $rota): void
    {
        if (! $this->mayManage($by, $rota)) {
            throw new PlanningException('You may not change this rota.');
        }
    }

    /** The weekday names, for the screens. @return list<string> */
    public static function weekdays(): array
    {
        return ServiceTime::WEEKDAYS;
    }
}
