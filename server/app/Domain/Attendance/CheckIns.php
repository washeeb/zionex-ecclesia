<?php

namespace App\Domain\Attendance;

use App\Models\Attendance;
use App\Models\Member;
use App\Models\Service;
use App\Models\User;
use App\Security\Authorizer;
use Illuminate\Support\Str;
use ZionEX\Platform\Audit\Recorder;

/**
 * Checking people in at a service: by the QR code on their member card (any member of the church may visit another
 * assembly with it) or by name (people at the assemblies where the clerk records attendance). Checking someone in
 * twice is harmless: the first time stands. A mistake is taken off with a reason and stays marked.
 */
final class CheckIns
{
    /** What the QR code on a member card holds before the card's own code. */
    public const CARD_PREFIX = 'ZOE1-';

    public function __construct(private readonly Recorder $recorder, private readonly Authorizer $authz, private readonly Services $services) {}

    /** @return array{0: Attendance, 1: bool} the check-in, and whether they were already checked in */
    public function byName(User $by, Service $service, Member $member): array
    {
        if ($member->church_id !== $by->church_id || ! in_array($member->unit_id, $this->authz->reach($by, 'attendance.record'), true)) {
            throw new AttendanceException('You may check in by name only people at the assemblies where you record attendance. Scan their member card instead.');
        }

        return $this->checkIn($by, $service, $member, 'name');
    }

    /** @return array{0: Attendance, 1: bool, 2: Member} */
    public function byCard(User $by, Service $service, string $scanned): array
    {
        $code = strtoupper(trim($scanned));
        $code = str_starts_with($code, self::CARD_PREFIX) ? substr($code, strlen(self::CARD_PREFIX)) : $code;
        $member = $code === '' ? null : Member::query()->where('church_id', $by->church_id)->where('card_code', $code)->first();
        if (! $member) {
            throw new AttendanceException('That card is not known here. It may have been replaced: check the person in by name.');
        }

        return [...$this->checkIn($by, $service, $member, 'card'), $member];
    }

    /** @return array{0: Attendance, 1: bool} */
    public function checkIn(User $by, Service $service, Member $member, string $how): array
    {
        if (! $this->services->mayRecord($by, $service)) {
            throw new AttendanceException('You may not record attendance at this service.');
        }
        $this->services->mustBeOpen($service);
        if ($member->church_id !== $service->church_id || $member->status !== 'active') {
            throw new AttendanceException($member->status === 'erased' ? 'This record was erased.' : "{$member->name()}'s record is closed ({$member->status}). Reopen it first.");
        }

        return $this->recorder->transaction(function () use ($by, $service, $member, $how) {
            $found = Attendance::query()->where('service_id', $service->id)->where('member_id', $member->id)->lockForUpdate()->first();
            if ($found && ! $found->removed_at) {
                return [$found, true];
            }
            $a = $found ?? new Attendance(['church_id' => $service->church_id, 'service_id' => $service->id, 'member_id' => $member->id]);
            $a->fill(['how' => $how, 'checked_in_at' => now(), 'checked_in_by' => $by->id, 'removed_at' => null, 'removed_by' => null]);

            return [$this->recorder->save($by->actor(), $a, 'attendance.checked_in'), false];
        });
    }

    public function remove(User $by, Attendance $a, string $reason): Attendance
    {
        $service = $a->service;
        if (! $this->services->mayRecord($by, $service)) {
            throw new AttendanceException('You may not record attendance at this service.');
        }
        $this->services->mustBeOpen($service);
        if ($a->removed_at) {
            throw new AttendanceException('This check-in was already taken off.');
        }
        if ($a->how === 'children' && $service->childCheckins()->where('child_id', $a->member_id)->where('status', 'in')->exists()) {
            throw new AttendanceException('This child is still in a children\'s room: they are taken off when collected.');
        }
        $reason = trim($reason);
        if ($reason === '') {
            throw new AttendanceException('Give a reason. It is kept in the audit trail.');
        }
        $a->fill(['removed_at' => now(), 'removed_by' => $by->id]);

        return $this->recorder->save($by->actor(), $a, 'attendance.removed', mb_substr($reason, 0, 255));
    }

    /** The member's card code, made the first time a card is printed; a new one replaces a lost card. */
    public function cardCode(User $by, Member $member, bool $replace = false): string
    {
        if ($member->status === 'erased') {
            throw new AttendanceException('This record was erased.');
        }
        if (! $this->authz->allows($by, 'members.manage', $member->unit) && ! $this->authz->allows($by, 'attendance.record', $member->unit)) {
            throw new AttendanceException('You may not print member cards here.');
        }
        if ($member->card_code && ! $replace) {
            return $member->card_code;
        }
        do {
            $code = strtoupper(Str::random(12));
        } while (Member::query()->where('card_code', $code)->exists());
        $member->card_code = $code;
        $this->recorder->save($by->actor(), $member, $replace ? 'member.card_replaced' : 'member.card_made');

        return $code;
    }
}
