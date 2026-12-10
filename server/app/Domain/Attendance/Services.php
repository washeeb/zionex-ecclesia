<?php

namespace App\Domain\Attendance;

use App\Models\ChurchUnit;
use App\Models\Service;
use App\Models\ServiceTime;
use App\Models\User;
use App\Security\Authorizer;
use Carbon\CarbonImmutable;
use ZionEX\Platform\Audit\Recorder;

/**
 * Services (part 2b). An assembly keeps its regular service times; on the day the service is started from one (once
 * per time and day) or by hand for a one-off. People are checked in while it is open; the ushers' headcount sits beside
 * the named check-ins. It closes only when every child has been collected.
 *
 * Who: attendance.record at the assembly (or above) runs services and keeps the service times.
 */
final class Services
{
    public function __construct(private readonly Recorder $recorder, private readonly Authorizer $authz) {}

    public function addTime(User $by, ChurchUnit $assembly, string $name, int $weekday, string $startsAt, bool $hasChildren): ServiceTime
    {
        $this->mustRecord($by, $assembly);
        $this->openAssembly($assembly);

        return $this->recorder->save($by->actor(), new ServiceTime(['church_id' => $by->church_id, 'unit_id' => $assembly->id] + $this->time($name, $weekday, $startsAt, $hasChildren)),
            'service_time.created');
    }

    public function updateTime(User $by, ServiceTime $time, string $name, int $weekday, string $startsAt, bool $hasChildren): ServiceTime
    {
        $this->mustRecord($by, $time->unit);
        $time->fill($this->time($name, $weekday, $startsAt, $hasChildren));

        return $this->recorder->save($by->actor(), $time, 'service_time.updated');
    }

    public function setTimeActive(User $by, ServiceTime $time, bool $active, string $reason): ServiceTime
    {
        $this->mustRecord($by, $time->unit);
        $time->is_active = $active;

        return $this->recorder->save($by->actor(), $time, $active ? 'service_time.reopened' : 'service_time.closed', $this->reason($reason));
    }

    /** Today's (or another day's) service from a regular time: the same one if somebody already started it. */
    public function startFromTime(User $by, ServiceTime $time, ?string $on = null): Service
    {
        $this->mustRecord($by, $time->unit);
        if (! $time->is_active) {
            throw new AttendanceException('That service time is closed. Reopen it, or start a one-off service.');
        }
        $day = $this->day($on);

        return $this->recorder->transaction(function () use ($by, $time, $day) {
            ServiceTime::query()->whereKey($time->id)->lockForUpdate()->first();
            $found = Service::query()->where('service_time_id', $time->id)->whereDate('held_on', $day)->first();

            return $found ?? $this->recorder->save($by->actor(), new Service(['church_id' => $by->church_id, 'unit_id' => $time->unit_id, 'service_time_id' => $time->id,
                'name' => $time->name, 'held_on' => $day, 'starts_at' => $time->starts_at, 'has_children' => $time->has_children, 'created_by' => $by->id]), 'service.started');
        });
    }

    /** A one-off service (a crusade night, a funeral, a special service). */
    public function start(User $by, ChurchUnit $assembly, string $name, ?string $on, ?string $startsAt, bool $hasChildren): Service
    {
        $this->mustRecord($by, $assembly);
        $this->openAssembly($assembly);
        $t = $this->time($name, 0, $startsAt ?? '00:00', $hasChildren);

        return $this->recorder->save($by->actor(), new Service(['church_id' => $by->church_id, 'unit_id' => $assembly->id, 'name' => $t['name'], 'held_on' => $this->day($on),
            'starts_at' => $startsAt ? $t['starts_at'] : null, 'has_children' => $hasChildren, 'created_by' => $by->id]), 'service.started');
    }

    /** The ushers' count of everyone in the hall (named check-ins or not). */
    public function headcount(User $by, Service $service, ?int $adults, ?int $children): Service
    {
        $this->mustRecord($by, $service->unit);
        foreach ([$adults, $children] as $n) {
            if ($n !== null && ($n < 0 || $n > 1000000)) {
                throw new AttendanceException('A headcount is a whole number from 0.');
            }
        }
        $service->fill(['headcount_adults' => $adults, 'headcount_children' => $children]);

        return $this->recorder->save($by->actor(), $service, 'service.headcount');
    }

    public function close(User $by, Service $service): Service
    {
        $this->mustRecord($by, $service->unit);
        $this->mustBeOpen($service);
        $left = $service->childCheckins()->where('status', 'in')->count();
        if ($left > 0) {
            throw new AttendanceException($left === 1 ? 'A child is still checked in. Every child must be collected before the service closes.'
                : "{$left} children are still checked in. Every child must be collected before the service closes.");
        }
        $service->fill(['status' => 'closed', 'closed_at' => now(), 'closed_by' => $by->id]);

        return $this->recorder->save($by->actor(), $service, 'service.closed');
    }

    public function reopen(User $by, Service $service, string $reason): Service
    {
        $this->mustRecord($by, $service->unit);
        if ($service->status === 'open') {
            throw new AttendanceException('This service is already open.');
        }
        $service->fill(['status' => 'open', 'closed_at' => null, 'closed_by' => null]);

        return $this->recorder->save($by->actor(), $service, 'service.reopened', $this->reason($reason));
    }

    public function mayRecord(User $by, Service $service): bool
    {
        return $service->church_id === $by->church_id && $this->authz->allows($by, 'attendance.record', $service->unit);
    }

    public function mayView(User $by, Service $service): bool
    {
        return $service->church_id === $by->church_id
            && ($this->authz->allows($by, 'attendance.view', $service->unit) || $this->authz->allows($by, 'attendance.record', $service->unit));
    }

    public function mustBeOpen(Service $service): void
    {
        if ($service->status !== 'open') {
            throw new AttendanceException('This service is closed. Reopen it to change who was there.');
        }
    }

    /** @return array{name: string, weekday: int, starts_at: string, has_children: bool} */
    private function time(string $name, int $weekday, string $startsAt, bool $hasChildren): array
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100) {
            throw new AttendanceException('Give the service a name of up to 100 characters.');
        }
        if ($weekday < 0 || $weekday > 6) {
            throw new AttendanceException('Choose a day of the week.');
        }
        if (! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $startsAt)) {
            throw new AttendanceException('Give the starting time as hours and minutes, such as 08:30.');
        }

        return ['name' => $name, 'weekday' => $weekday, 'starts_at' => $startsAt, 'has_children' => $hasChildren];
    }

    private function day(?string $on): string
    {
        try {
            $day = $on ? CarbonImmutable::parse($on) : CarbonImmutable::today();
        } catch (\Throwable) {
            throw new AttendanceException('That date does not look right.');
        }
        if ($day->greaterThan(CarbonImmutable::today()->addDays(7))) {
            throw new AttendanceException('A service can be started up to a week ahead.');
        }

        return $day->toDateString();
    }

    private function openAssembly(ChurchUnit $unit): void
    {
        if ($unit->level !== 'assembly' || ! $unit->is_active) {
            throw new AttendanceException('Services are held at an open assembly. Choose one.');
        }
    }

    private function mustRecord(User $by, ?ChurchUnit $at): void
    {
        if (! $at || $at->church_id !== $by->church_id || ! $this->authz->allows($by, 'attendance.record', $at)) {
            throw new AttendanceException('You may not do that here.');
        }
    }

    private function reason(string $reason): string
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new AttendanceException('Give a reason. It is kept in the audit trail.');
        }

        return mb_substr($reason, 0, 255);
    }
}
