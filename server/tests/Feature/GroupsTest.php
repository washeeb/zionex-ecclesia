<?php

use App\Domain\Church\Departments;
use App\Domain\Groups\GroupException;
use App\Domain\Groups\Groups;
use App\Domain\Members\Members;
use App\Models\GroupMember;
use App\Security\Scope;

// Part 4: who is in each group and department, their roles there, group meetings and who was present, the leaders.

/** Lamashegu with a Youth department, a youth cell under it, and three members (Bolgatanga has one more). */
function groupsAtLamashegu(): array
{
    [$church, $owner, $district, $lamashegu, $bolga] = churchWithAssemblies();
    $members = app(Members::class);
    $add = fn ($at, $first) => $members->add($owner, $at, ['first_name' => $first, 'last_name' => 'Mensah'], stage('member'));
    $ama = $add($lamashegu, 'Ama');
    $kofi = $add($lamashegu, 'Kofi');
    $esi = $add($lamashegu, 'Esi');
    $yaw = $add($bolga, 'Yaw');
    $youth = app(Departments::class)->add($owner, 'Youth');
    $cell = app(Departments::class)->addGroup($owner, $lamashegu, 'Youth cell A', $youth, 'cell');

    return compact('church', 'owner', 'district', 'lamashegu', 'bolga', 'ama', 'kofi', 'esi', 'yaw', 'youth', 'cell');
}

it('keeps who is in a group, their roles, and the history when they leave', function () {
    ['owner' => $owner, 'cell' => $cell, 'ama' => $ama, 'kofi' => $kofi, 'yaw' => $yaw] = groupsAtLamashegu();
    $groups = app(Groups::class);

    $lead = $groups->join($owner, $cell, $ama, 'leader', now()->subMonth()->toDateString());
    $groups->join($owner, $cell, $kofi);
    expect(fn () => $groups->join($owner, $cell, $kofi))->toThrow(GroupException::class, 'already in')
        ->and(fn () => $groups->join($owner, $cell, $yaw))->toThrow(GroupException::class, 'not to Lamashegu')
        ->and(fn () => $groups->join($owner, $cell, $ama, 'boss'))->toThrow(GroupException::class);

    $groups->setRole($owner, $lead, 'assistant');
    $groups->leave($owner, $lead->fresh());
    expect($lead->fresh()->left_on->isToday())->toBeTrue()
        ->and(fn () => $groups->leave($owner, $lead->fresh()))->toThrow(GroupException::class, 'already left');
    // Leaving keeps the row; they may join again.
    $groups->join($owner, $cell, $ama);
    expect(GroupMember::query()->where('member_id', $ama->id)->count())->toBe(2);

    $this->actingAs($owner)->getJson("/api/groups/{$cell->id}")->assertOk()->assertJsonCount(2, 'members')->assertJsonCount(1, 'former')
        ->assertJsonPath('can.manage', true);
    // The groups list shows it with its people (it once loaded the place without its church, and showed nothing).
    $pastor = staffWith($owner, 'pastor', $cell->unit, 'pastor@example.test');
    $this->actingAs($pastor)->getJson('/api/groups')->assertOk()->assertJsonPath('0.name', 'Youth cell A')->assertJsonPath('0.members', 2)
        ->assertJsonPath('0.can_open', true);
});

it('lets the group leader record meetings, and only the group\'s own people', function () {
    ['owner' => $owner, 'lamashegu' => $lamashegu, 'cell' => $cell, 'ama' => $ama, 'kofi' => $kofi, 'esi' => $esi, 'youth' => $youth] = groupsAtLamashegu();
    $groups = app(Groups::class);
    $groups->join($owner, $cell, $ama, 'leader', now()->subWeek()->toDateString());
    $groups->join($owner, $cell, $kofi, 'member', now()->subWeek()->toDateString());
    $leader = staffWith($owner, 'group_leader', Scope::group($cell), 'leader@example.test');
    $other = app(Departments::class)->addGroup($owner, $lamashegu, 'Choir', null, 'choir');

    $m = $groups->meeting($leader, $cell, today()->toDateString(), 'Faith', 2, [$ama->id]);
    expect($m->present()->count())->toBe(1);
    // Recording the same day again corrects it.
    $groups->meeting($leader, $cell, today()->toDateString(), 'Faith', 3, [$ama->id, $kofi->id]);
    expect($cell->meetings()->count())->toBe(1)->and($m->fresh()->visitors)->toBe(3)->and($m->present()->count())->toBe(2);
    expect(fn () => $groups->meeting($leader, $cell, today()->toDateString(), null, 0, [$esi->id]))->toThrow(GroupException::class, 'in the group')
        ->and(fn () => $groups->meeting($leader, $cell, now()->addDay()->toDateString(), null, 0, []))->toThrow(GroupException::class)
        ->and(fn () => $groups->meeting($leader, $other, today()->toDateString(), null, 0, []))->toThrow(GroupException::class, 'may not record');
    // The leader sees their group but cannot change who is in it, and does not see other groups.
    expect(fn () => $groups->join($leader, $cell, $esi))->toThrow(GroupException::class);
    $this->actingAs($leader)->getJson("/api/groups/{$cell->id}")->assertOk()->assertJsonPath('members.0.present', 1)->assertJsonPath('can.record', true)
        ->assertJsonPath('can.manage', false);
    $this->actingAs($leader)->getJson("/api/groups/{$other->id}")->assertNotFound();
    $this->actingAs($leader)->getJson("/api/groups/{$cell->id}/register?on=".today()->toDateString())->assertOk()->assertJsonCount(2, 'present');

    // A department head keeps the people of their department's groups.
    $head = staffWith($owner, 'department_head', Scope::department($lamashegu, $youth), 'head@example.test');
    expect($groups->join($head, $cell, $esi)->role)->toBe('member')
        ->and(fn () => $groups->join($head, $other, $esi))->toThrow(GroupException::class);
});

it('keeps who serves in each department, the leaders list, and ends it all on erase', function () {
    ['owner' => $owner, 'lamashegu' => $lamashegu, 'bolga' => $bolga, 'cell' => $cell, 'ama' => $ama, 'kofi' => $kofi, 'yaw' => $yaw, 'youth' => $youth] = groupsAtLamashegu();
    $groups = app(Groups::class);
    $head = staffWith($owner, 'department_head', Scope::department($lamashegu, $youth), 'head@example.test');

    $groups->joinDepartment($head, $youth, $ama, 'leader');
    $groups->joinDepartment($head, $youth, $kofi);
    expect(fn () => $groups->joinDepartment($head, $youth, $yaw))->toThrow(GroupException::class) // Bolgatanga is not theirs
        ->and(fn () => $groups->joinDepartment($head, $youth, $kofi))->toThrow(GroupException::class, 'already serves');
    $groups->joinDepartment($owner, $youth, $yaw);
    $groups->join($owner, $cell, $kofi, 'leader');

    $this->actingAs($head)->getJson('/api/ministries')->assertOk()->assertJsonPath('total', 2);
    $this->actingAs($owner)->getJson('/api/ministries?unit_id='.$bolga->id)->assertOk()->assertJsonPath('total', 1);
    $leaders = collect($this->actingAs($owner)->getJson('/api/leaders')->assertOk()->json());
    expect($leaders->map(fn ($l) => $l['member']['name'].' '.$l['role'].' '.$l['name'])->all())->toBe(['Ama Mensah Leader Youth', 'Kofi Mensah Leader Youth cell A']);
    $this->actingAs($owner)->getJson("/api/members/{$kofi->id}")->assertOk()->assertJsonPath('groups.0.name', 'Youth cell A')->assertJsonPath('ministries.0.name', 'Youth');

    app(Members::class)->erase($owner, $kofi, 'Asked to be forgotten');
    $this->actingAs($owner)->getJson('/api/ministries')->assertOk()->assertJsonPath('total', 2);
    expect($cell->memberships()->whereNull('left_on')->count())->toBe(0);
});
