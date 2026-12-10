<?php

namespace App\Domain\Groups;

use App\Http\Controllers\Api\MemberController;
use App\Models\ChurchGroup;
use App\Models\Department;
use App\Models\DepartmentMember;
use App\Models\GroupMeeting;
use App\Models\GroupMember;
use App\Models\Member;
use App\Models\User;
use App\Security\Authorizer;
use App\Security\Scope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use ZionEX\Platform\Audit\Recorder;

/**
 * Groups and ministries (part 4): who is in each group and department, with their role there, and group meetings
 * with who was present.
 *  - See a group's people and meetings: groups.view and members.view for the group (a group leader's role covers it).
 *  - Keep who is in it and its leaders: groups.manage for the group (the place's leaders, the department's head).
 *  - Record a meeting: attendance.record for the group (the group leader), or groups.manage.
 * Departments work the same, for the department at the person's assembly. Leaving keeps the row, so the history stays.
 */
final class Groups
{
    public function __construct(private readonly Recorder $recorder, private readonly Authorizer $authz) {}

    public function join(User $by, ChurchGroup $group, Member $member, string $role = 'member', ?string $on = null): GroupMember
    {
        $this->mustManage($by, Scope::group($group));
        if (! $group->is_active) {
            throw new GroupException('This group is closed.');
        }
        $this->mayJoin($member, $group->church_id);
        if (! in_array($member->unit_id, MemberController::placesUnder($group->unit), true)) {
            throw new GroupException("{$member->name()} belongs to {$member->unit->name}, not to {$group->unit->name} or a place under it.");
        }
        if ($group->memberships()->whereNull('left_on')->where('member_id', $member->id)->exists()) {
            throw new GroupException("{$member->name()} is already in {$group->name}.");
        }

        return $this->recorder->save($by->actor(), new GroupMember(['church_id' => $group->church_id, 'group_id' => $group->id, 'member_id' => $member->id,
            'role' => $this->role($role), 'joined_on' => $this->day($on)]), 'group_member.joined');
    }

    public function joinDepartment(User $by, Department $department, Member $member, string $role = 'member', ?string $on = null): DepartmentMember
    {
        $this->mustManage($by, Scope::department($member->unit, $department));
        if (! $department->is_active || $department->church_id !== $member->church_id) {
            throw new GroupException('Choose an open department of this church.');
        }
        $this->mayJoin($member, $department->church_id);
        if (DepartmentMember::query()->where('department_id', $department->id)->where('member_id', $member->id)->whereNull('left_on')->exists()) {
            throw new GroupException("{$member->name()} already serves in {$department->name}.");
        }

        return $this->recorder->save($by->actor(), new DepartmentMember(['church_id' => $member->church_id, 'department_id' => $department->id,
            'unit_id' => $member->unit_id, 'member_id' => $member->id, 'role' => $this->role($role), 'joined_on' => $this->day($on)]), 'department_member.joined');
    }

    public function setRole(User $by, GroupMember|DepartmentMember $m, string $role): GroupMember|DepartmentMember
    {
        $this->mustManage($by, $this->scopeOf($m));
        $this->current($m);
        $m->role = $this->role($role);

        return $this->recorder->save($by->actor(), $m, $m instanceof GroupMember ? 'group_member.role' : 'department_member.role');
    }

    public function leave(User $by, GroupMember|DepartmentMember $m, ?string $on = null): GroupMember|DepartmentMember
    {
        $this->mustManage($by, $this->scopeOf($m));
        $this->current($m);
        $left = $this->day($on);
        if ($left < $m->joined_on->toDateString()) {
            throw new GroupException('They cannot leave before they joined.');
        }
        $m->left_on = $left;

        return $this->recorder->save($by->actor(), $m, $m instanceof GroupMember ? 'group_member.left' : 'department_member.left');
    }

    /**
     * A meeting and who was present, recorded (or corrected) in one go. Present must be people in the group on that
     * day. @param list<string> $present member ids
     */
    public function meeting(User $by, ChurchGroup $group, string $on, ?string $topic, int $visitors, array $present): GroupMeeting
    {
        if (! $this->mayRecord($by, $group)) {
            throw new GroupException('You may not record this group\'s meetings.');
        }
        $day = $this->day($on);
        if ($day > CarbonImmutable::today()->toDateString()) {
            throw new GroupException('Record a meeting on the day or after it.');
        }
        if ($visitors < 0 || $visitors > 10000) {
            throw new GroupException('Give the number of visitors.');
        }
        $topic = trim((string) $topic);
        if (mb_strlen($topic) > 200) {
            throw new GroupException('Keep the topic under 200 characters.');
        }
        $roster = $this->rosterOn($group, $day);
        $present = array_values(array_unique($present));
        if (array_diff($present, $roster) !== []) {
            throw new GroupException('Mark only people who were in the group on that day.');
        }

        return $this->recorder->transaction(function () use ($by, $group, $day, $topic, $visitors, $present) {
            $meeting = GroupMeeting::query()->where('group_id', $group->id)->whereDate('held_on', $day)->lockForUpdate()->first()
                ?? new GroupMeeting(['church_id' => $group->church_id, 'group_id' => $group->id, 'held_on' => $day, 'recorded_by' => $by->id]);
            $before = $meeting->exists ? $meeting->present()->pluck('members.id')->sort()->values()->all() : [];
            $meeting->fill(['topic' => $topic === '' ? null : $topic, 'visitors' => $visitors]);
            $this->recorder->save($by->actor(), $meeting, $meeting->exists ? 'group_meeting.updated' : 'group_meeting.recorded');
            $after = collect($present)->sort()->values()->all();
            if ($before !== $after) {
                $meeting->present()->detach(array_values(array_diff($before, $after)));
                foreach (array_diff($after, $before) as $id) {
                    $meeting->present()->attach($id, ['id' => (string) Str::uuid7(), 'church_id' => $group->church_id]);
                }
                $this->recorder->audit->record($by->actor(), 'group_meeting.present', $meeting, ['present' => [count($before), count($after)]]);
            }

            return $meeting;
        });
    }

    /** Ids of the people in the group on a day. @return list<string> */
    public function rosterOn(ChurchGroup $group, string $day): array
    {
        return $group->memberships()->whereDate('joined_on', '<=', $day)->where(fn ($q) => $q->whereNull('left_on')->orWhereDate('left_on', '>', $day))
            ->pluck('member_id')->all();
    }

    public function mayView(User $me, ChurchGroup $group): bool
    {
        $s = Scope::group($group);

        return $group->church_id === $me->church_id && $this->authz->allows($me, 'groups.view', $s) && $this->authz->allows($me, 'members.view', $s);
    }

    public function mayManage(User $me, ChurchGroup $group): bool
    {
        return $group->church_id === $me->church_id && $this->authz->allows($me, 'groups.manage', Scope::group($group));
    }

    public function mayRecord(User $me, ChurchGroup $group): bool
    {
        return $group->church_id === $me->church_id && $group->is_active
            && ($this->authz->allows($me, 'attendance.record', Scope::group($group)) || $this->mayManage($me, $group));
    }

    public function scopeOf(GroupMember|DepartmentMember $m): Scope
    {
        return $m instanceof GroupMember ? Scope::group($m->group) : Scope::department($m->unit, $m->department);
    }

    private function mayJoin(Member $member, string $churchId): void
    {
        if ($member->church_id !== $churchId || $member->status !== 'active') {
            throw new GroupException('Choose an active member of this church.');
        }
    }

    private function current(GroupMember|DepartmentMember $m): void
    {
        if ($m->left_on !== null) {
            throw new GroupException('They have already left.');
        }
    }

    private function mustManage(User $by, Scope $scope): void
    {
        if ($scope->unit->church_id !== $by->church_id || ! $this->authz->allows($by, 'groups.manage', $scope)) {
            throw new GroupException('You may not change who is in it.');
        }
    }

    private function role(string $role): string
    {
        if (! isset(GroupMember::ROLES[$role])) {
            throw new GroupException('Choose leader, assistant leader, secretary or member.');
        }

        return $role;
    }

    private function day(?string $on): string
    {
        try {
            return $on ? CarbonImmutable::parse($on)->toDateString() : CarbonImmutable::today()->toDateString();
        } catch (\Throwable) {
            throw new GroupException('That is not a date.');
        }
    }
}
