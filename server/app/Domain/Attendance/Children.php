<?php

namespace App\Domain\Attendance;

use App\Domain\Members\Photos;
use App\Models\ChildCheckin;
use App\Models\ChildCollector;
use App\Models\ChildRoom;
use App\Models\ChurchUnit;
use App\Models\Member;
use App\Models\Service;
use App\Models\User;
use App\Security\Authorizer;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Throwable;
use ZionEX\Platform\Audit\Recorder;

/**
 * Children's check-in (part 2b). A parent checks one or more children into their rooms and gets one pick-up code for
 * the visit: it is on the parent's tag and each child's label, on the screen, and sent by e-mail when they ask. A child
 * is collected only with the code, by someone the staff can check against the photos of those allowed to collect the
 * child (or who brought them). Without the code, or by someone not on the list, staff may still release the child
 * with a reason, which goes into the audit trail. A wrong code is counted on the check-in.
 *
 * Who: attendance.record at the assembly runs the rooms and the desk; members.manage may also keep the list of who
 * may collect a child.
 */
final class Children
{
    /** No 0/O, 1/I/L, 2/Z, 5/S, 6/G, 8/B: easy to read off a label and say aloud. */
    private const CODE_LETTERS = 'ACDEFHJKMNPRTUVWXY3479';

    public function __construct(private readonly Recorder $recorder, private readonly Authorizer $authz, private readonly Services $services,
        private readonly CheckIns $checkIns) {}

    public function addRoom(User $by, ChurchUnit $assembly, string $name, ?int $minAge, ?int $maxAge, ?int $capacity): ChildRoom
    {
        $this->mustRecordAt($by, $assembly);
        if ($assembly->level !== 'assembly' || ! $assembly->is_active) {
            throw new AttendanceException('Children\'s rooms belong to an open assembly. Choose one.');
        }

        return $this->recorder->save($by->actor(), new ChildRoom(['church_id' => $by->church_id, 'unit_id' => $assembly->id] + $this->room($name, $minAge, $maxAge, $capacity)),
            'child_room.created');
    }

    public function updateRoom(User $by, ChildRoom $room, string $name, ?int $minAge, ?int $maxAge, ?int $capacity): ChildRoom
    {
        $this->mustRecordAt($by, $room->unit);
        $room->fill($this->room($name, $minAge, $maxAge, $capacity));

        return $this->recorder->save($by->actor(), $room, 'child_room.updated');
    }

    public function setRoomActive(User $by, ChildRoom $room, bool $active, string $reason): ChildRoom
    {
        $this->mustRecordAt($by, $room->unit);
        if (! $active && ChildCheckin::query()->where('room_id', $room->id)->where('status', 'in')->exists()) {
            throw new AttendanceException('Children are still checked into this room. Close it after they are collected.');
        }
        $room->is_active = $active;

        return $this->recorder->save($by->actor(), $room, $active ? 'child_room.reopened' : 'child_room.closed', $this->reason($reason));
    }

    /** Someone allowed to collect the child: a member, or a named person (with a photo only if they agreed to it). */
    public function addCollector(User $by, Member $child, ?Member $member, ?string $name, ?string $phone, string $relationship, ?UploadedFile $photo, bool $photoAgreed): ChildCollector
    {
        $this->mustKeepCollectors($by, $child);
        $relationship = trim($relationship);
        if ($relationship === '' || mb_strlen($relationship) > 50) {
            throw new AttendanceException('Say how they are related to the child (mother, uncle, neighbour…).');
        }
        if ($member) {
            if ($member->church_id !== $child->church_id || $member->status !== 'active' || $member->is($child)) {
                throw new AttendanceException('Choose an active member other than the child.');
            }
            if ($child->collectors()->where('is_active', true)->where('collector_member_id', $member->id)->exists()) {
                throw new AttendanceException("{$member->name()} may already collect {$child->first_name}.");
            }
            $name = null;
            $phone = null;
        } else {
            $name = trim((string) $name);
            if ($name === '' || mb_strlen($name) > 150) {
                throw new AttendanceException('Give the name of the person who may collect the child.');
            }
        }
        if ($photo && ! $photoAgreed) {
            throw new AttendanceException('Keep a photo only when the person agrees to it. Tick that they did.');
        }
        if ($photo && $member) {
            throw new AttendanceException('A member\'s own photo is used. Add it on their record.');
        }
        $path = $photo ? Photos::store($photo, 'collectors') : null;
        try {
            return $this->recorder->save($by->actor(), new ChildCollector(['church_id' => $child->church_id, 'child_id' => $child->id,
                'collector_member_id' => $member?->id, 'name' => $name, 'phone' => $phone ? mb_substr(trim($phone), 0, 30) : null, 'relationship' => $relationship,
                'photo_path' => $path, 'photo_agreed_at' => $path ? now() : null]), 'child_collector.added');
        } catch (Throwable $e) {
            Photos::delete($path);
            throw $e;
        }
    }

    public function removeCollector(User $by, ChildCollector $collector, string $reason): ChildCollector
    {
        $this->mustKeepCollectors($by, $collector->child);
        if (! $collector->is_active) {
            throw new AttendanceException('They are already off the list.');
        }
        $old = $collector->photo_path;
        $collector->fill(['is_active' => false, 'photo_path' => null, 'photo_agreed_at' => null]);
        $saved = $this->recorder->save($by->actor(), $collector, 'child_collector.removed', $this->reason($reason));
        Photos::delete($old);

        return $saved;
    }

    /**
     * Check children in together, each into a room, with one pick-up code for the visit.
     *
     * @param  list<array{child: Member, room: ChildRoom}>  $children
     * @return array{code: string, checkins: Collection<int, ChildCheckin>, emailed_to: string|null, email_error: string|null}
     */
    public function checkIn(User $by, Service $service, array $children, ?Member $broughtBy, ?string $broughtByName, bool $emailCode): array
    {
        if (! $this->services->mayRecord($by, $service)) {
            throw new AttendanceException('You may not record attendance at this service.');
        }
        $this->services->mustBeOpen($service);
        if (! $service->has_children) {
            throw new AttendanceException('This service has no children\'s check-in. Turn it on for the service time, or start the service with it.');
        }
        if ($children === []) {
            throw new AttendanceException('Choose at least one child.');
        }
        $broughtByName = trim((string) $broughtByName) ?: null;
        if (! $broughtBy && ! $broughtByName) {
            throw new AttendanceException('Say who brought the children: they get the parent\'s tag.');
        }
        if ($broughtBy && ($broughtBy->church_id !== $service->church_id || $broughtBy->status !== 'active')) {
            throw new AttendanceException('Choose an active member as the one who brought them.');
        }

        $result = $this->recorder->transaction(function () use ($by, $service, $children, $broughtBy, $broughtByName) {
            Service::query()->whereKey($service->id)->lockForUpdate()->first();
            $code = $this->newCode($service);
            $made = collect();
            $perRoom = [];
            foreach ($children as ['child' => $child, 'room' => $room]) {
                if ($room->unit_id !== $service->unit_id || ! $room->is_active) {
                    throw new AttendanceException("Choose an open room at {$service->unit->name} for {$child->first_name}.");
                }
                if (ChildCheckin::query()->where('service_id', $service->id)->where('child_id', $child->id)->where('status', 'in')->exists()) {
                    throw new AttendanceException("{$child->name()} is already checked in.");
                }
                $perRoom[$room->id] = ($perRoom[$room->id] ?? ChildCheckin::query()->where('service_id', $service->id)->where('room_id', $room->id)->where('status', 'in')->count()) + 1;
                if ($room->capacity && $perRoom[$room->id] > $room->capacity) {
                    throw new AttendanceException("{$room->name} is full ({$room->capacity} children). Choose another room.");
                }
                [$attendance] = $this->checkIns->checkIn($by, $service, $child, 'children');
                $made->push($this->recorder->save($by->actor(), new ChildCheckin(['church_id' => $service->church_id, 'service_id' => $service->id,
                    'child_id' => $child->id, 'room_id' => $room->id, 'code' => $code, 'brought_by_member_id' => $broughtBy?->id,
                    'brought_by_name' => $broughtBy ? null : mb_substr($broughtByName, 0, 150), 'checked_in_at' => now(), 'checked_in_by' => $by->id]),
                    'child.checked_in'));
            }

            return ['code' => $code, 'checkins' => $made];
        });

        [$to, $error] = $emailCode ? $this->emailCode($service, $broughtBy, $result['code'], $result['checkins']) : [null, null];

        return $result + ['emailed_to' => $to, 'email_error' => $error];
    }

    /** The children still in, checked in at this service with this code. @return Collection<int, ChildCheckin> */
    public function withCode(User $by, Service $service, string $code): Collection
    {
        $this->mustRecordService($by, $service);

        return ChildCheckin::query()->where('service_id', $service->id)->where('status', 'in')->where('code', strtoupper(trim($code)))
            ->with('child', 'room', 'broughtBy')->get();
    }

    /**
     * Hand a child over. With the code (checked here) and someone on the list or who brought them; otherwise a reason
     * is needed, and goes into the audit trail. $collector: a ChildCollector id, 'brought' (who brought them), or null
     * with $otherName for someone else.
     */
    public function collect(User $by, ChildCheckin $checkin, ?string $code, ?string $collector, ?string $otherName, ?string $reason): ChildCheckin
    {
        $service = $checkin->service;
        $this->mustRecordService($by, $service);
        if ($checkin->status !== 'in') {
            throw new AttendanceException("{$checkin->child->first_name} was already collected at {$checkin->collected_at->format('H:i')}.");
        }
        $code = strtoupper(trim((string) $code));
        $reason = trim((string) $reason);
        // After five wrong codes the code no longer counts (someone may be guessing): staff release with a reason.
        if ($code !== '' && $checkin->wrong_codes >= 5) {
            throw new AttendanceException('Too many wrong codes were tried for this child. Check who is collecting and release the child with a reason.');
        }
        if ($code !== '' && ! hash_equals($checkin->code, $code)) {
            $checkin->wrong_codes++;
            $this->recorder->save($by->actor(), $checkin, 'child.wrong_code');
            throw new AttendanceException('That code does not match. Ask for the parent\'s tag, or release the child with a reason.');
        }

        $collectorId = null;
        $name = null;
        if ($collector === 'brought') {
            $name = $checkin->brought_by_name ?? $checkin->broughtBy?->name();
        } elseif ($collector) {
            $c = ChildCollector::query()->where('child_id', $checkin->child_id)->where('is_active', true)->find($collector);
            if (! $c) {
                throw new AttendanceException('Choose someone on the list of those who may collect the child.');
            }
            $collectorId = $c->id;
        } else {
            $name = trim((string) $otherName);
            if ($name === '') {
                throw new AttendanceException('Say who is collecting the child.');
            }
        }
        $needsReason = $code === '' || ($collectorId === null && $collector !== 'brought');
        if ($needsReason && $reason === '') {
            throw new AttendanceException($code === '' ? 'Without the code, give a reason for releasing the child. It is kept in the audit trail.'
                : 'They are not on the list. Give a reason for releasing the child to them. It is kept in the audit trail.');
        }

        return $this->recorder->transaction(function () use ($by, $checkin, $code, $collectorId, $name, $needsReason, $reason) {
            $checkin->fill(['status' => 'collected', 'collected_at' => now(), 'collected_by' => $by->id, 'collector_id' => $collectorId,
                'collector_name' => $name ? mb_substr($name, 0, 150) : null, 'code_matched' => $code !== '']);

            return $this->recorder->save($by->actor(), $checkin, $needsReason ? 'child.released' : 'child.collected', $needsReason ? mb_substr($reason, 0, 255) : null);
        });
    }

    /** Children still in a room: at this service, or anywhere the person records attendance (services gone by). @return Collection<int, ChildCheckin> */
    public function stillIn(User $by, ?Service $service = null): Collection
    {
        return ChildCheckin::query()->where('church_id', $by->church_id)->where('status', 'in')
            ->when($service, fn ($q) => $q->where('service_id', $service->id))
            ->whereHas('service', fn ($s) => $s->whereIn('unit_id', $this->authz->reach($by, 'attendance.record')))
            ->with('child', 'room', 'service', 'broughtBy')->orderBy('checked_in_at')->get();
    }

    /** The room that suits the child's age at this assembly, if one does. */
    public function suggestRoom(Member $child, string $assemblyId): ?ChildRoom
    {
        $age = $child->age();

        return $age === null ? null : ChildRoom::query()->where('unit_id', $assemblyId)->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('min_age')->orWhere('min_age', '<=', $age))
            ->where(fn ($q) => $q->whereNull('max_age')->orWhere('max_age', '>=', $age))
            ->orderByRaw('coalesce(max_age, 99) - coalesce(min_age, 0)')->first();
    }

    public function mayKeepCollectors(User $by, Member $child): bool
    {
        return $child->church_id === $by->church_id && $child->status === 'active'
            && ($this->authz->allows($by, 'attendance.record', $child->unit) || $this->authz->allows($by, 'members.manage', $child->unit));
    }

    /** @return array{0: string|null, 1: string|null} sent to, or why not */
    private function emailCode(Service $service, ?Member $to, string $code, Collection $checkins): array
    {
        if (! $to?->email) {
            return [null, 'There is no e-mail address for the one who brought them, so the code was not sent. Show it on the screen or give the tag.'];
        }
        $names = $checkins->map(fn (ChildCheckin $c) => $c->child->first_name)->join(', ', ' and ');
        $church = $service->unit->name;
        try {
            Mail::raw("Your pick-up code for {$names} at {$church} ({$service->label()}) is {$code}.\n\nShow this code, or the parent's tag, to collect them. "
                ."Do not share it with anyone who should not collect them.\n\n".config('zoe.name'),
                fn ($m) => $m->to($to->email)->subject("Pick-up code {$code} for {$names}"));
        } catch (Throwable) {
            return [null, 'The e-mail could not be sent. Show the code on the screen or give the tag.'];
        }

        return [$to->email, null];
    }

    private function newCode(Service $service): string
    {
        $taken = ChildCheckin::query()->where('service_id', $service->id)->pluck('code')->flip();
        do {
            $code = '';
            for ($i = 0; $i < 4; $i++) {
                $code .= self::CODE_LETTERS[random_int(0, strlen(self::CODE_LETTERS) - 1)];
            }
        } while (isset($taken[$code]));

        return $code;
    }

    /** @return array{name: string, min_age: int|null, max_age: int|null, capacity: int|null} */
    private function room(string $name, ?int $minAge, ?int $maxAge, ?int $capacity): array
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100) {
            throw new AttendanceException('Give the room a name of up to 100 characters.');
        }
        foreach ([$minAge, $maxAge] as $a) {
            if ($a !== null && ($a < 0 || $a > 18)) {
                throw new AttendanceException('Ages run from 0 to 18.');
            }
        }
        if ($minAge !== null && $maxAge !== null && $minAge > $maxAge) {
            throw new AttendanceException('The youngest age cannot be above the oldest.');
        }
        if ($capacity !== null && ($capacity < 1 || $capacity > 1000)) {
            throw new AttendanceException('How many it holds is a number from 1, or leave it empty.');
        }

        return ['name' => $name, 'min_age' => $minAge, 'max_age' => $maxAge, 'capacity' => $capacity];
    }

    private function mustKeepCollectors(User $by, Member $child): void
    {
        if (! $this->mayKeepCollectors($by, $child)) {
            throw new AttendanceException('You may not change who collects this child.');
        }
    }

    private function mustRecordService(User $by, Service $service): void
    {
        if (! $this->services->mayRecord($by, $service)) {
            throw new AttendanceException('You may not record attendance at this service.');
        }
    }

    private function mustRecordAt(User $by, ?ChurchUnit $at): void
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
