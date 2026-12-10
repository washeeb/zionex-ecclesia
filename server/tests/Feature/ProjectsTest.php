<?php

use App\Domain\Church\Departments;
use App\Domain\Projects\ProjectException;
use App\Domain\Projects\Projects;
use App\Domain\Staff\StaffService;
use App\Models\Project;
use App\Models\ProjectTask;
use App\Security\RoleCatalog;
use App\Security\Scope;

// Part 8a: projects and tasks (paid extra). A lead runs the project; people given tasks move them along.

function projectsChurch(array $features = ['projects']): array
{
    [$church, $owner, $district, $lamashegu, $bolga] = churchWithAssemblies(['features' => $features]);

    return compact('church', 'owner', 'district', 'lamashegu', 'bolga') + ['projects' => app(Projects::class)];
}

it('stays shut unless the licence names projects', function () {
    ['owner' => $owner, 'lamashegu' => $lamashegu] = projectsChurch(['giving']);
    expect(collect(RoleCatalog::built())->keys())->not->toContain('projects.view');
    $this->actingAs($owner)->getJson('/api/projects')->assertOk()->assertJsonPath('total', 0)->assertJsonPath('can_start', false);
    $this->actingAs($owner)->postJson('/api/projects', ['unit_id' => $lamashegu->id, 'name' => 'Roof', 'kind' => 'building'])->assertStatus(422);
    $this->actingAs($owner)->getJson('/api/my-tasks')->assertOk()->assertJsonCount(0, 'rows');
    $menu = collect($this->actingAs($owner)->getJson('/api/shell')->json('menu.tabs'))->pluck('label');
    expect($menu)->not->toContain('Projects');
});

it('lets the lead run a project, tells people what they were given, and lets them move their own tasks', function () {
    ['owner' => $owner, 'district' => $district, 'lamashegu' => $lamashegu, 'bolga' => $bolga, 'projects' => $projects] = projectsChurch();
    $clerk = staffWith($owner, 'data_clerk', $lamashegu, 'clerk@zoe.test');
    $elder = staffWith($owner, 'elder', $lamashegu, 'elder@zoe.test');
    $bolgaPastor = staffWith($owner, 'pastor', $bolga, 'bolga@zoe.test');
    $districtPastor = staffWith($owner, 'district_pastor', $district, 'district@zoe.test');

    $r = $this->actingAs($owner)->postJson('/api/projects', ['unit_id' => $lamashegu->id, 'name' => 'New chapel roof', 'kind' => 'building', 'lead_id' => $clerk->id,
        'due_on' => today()->addMonths(3)->toDateString(), 'budget_minor' => 4500000])->assertCreated()->assertJsonPath('number', 'GCI-PJ000001');
    $roof = Project::query()->findOrFail($r->json('id'));
    expect($clerk->notifications()->first()->data['title'])->toBe('A project for you to lead');

    // Who sees it: the place and those above, the lead; not the assembly beside it.
    $this->actingAs($districtPastor)->getJson('/api/projects')->assertJsonPath('total', 1)->assertJsonPath('rows.0.lead.name', $clerk->name);
    $this->actingAs($bolgaPastor)->getJson('/api/projects')->assertJsonPath('total', 0);
    $this->actingAs($bolgaPastor)->getJson("/api/projects/{$roof->id}")->assertNotFound();
    $this->actingAs($clerk)->getJson("/api/projects/{$roof->id}")->assertOk()->assertJsonPath('can.run', true)->assertJsonPath('can.manage', false);

    // The lead gives out tasks and moves the project on, but does not change its details or cancel it.
    $this->actingAs($clerk)->getJson('/api/projects/options')->assertOk()->assertJsonFragment(['name' => $elder->name]);
    $task = $this->actingAs($clerk)->postJson("/api/projects/{$roof->id}/tasks", ['title' => 'Get three quotes for roofing sheets', 'assignee_id' => $elder->id,
        'due_on' => today()->toDateString()])->assertCreated()->json('id');
    $this->actingAs($clerk)->postJson("/api/projects/{$roof->id}/tasks", ['title' => 'Book the carpenter'])->assertCreated();
    expect($elder->notifications()->first()->data)->toMatchArray(['title' => 'A task for you', 'url' => '/my-tasks']);
    $this->actingAs($clerk)->postJson("/api/projects/{$roof->id}/status", ['status' => 'active'])->assertOk();
    expect($roof->fresh()->starts_on->toDateString())->toBe(today()->toDateString());
    $this->actingAs($clerk)->patchJson("/api/projects/{$roof->id}", ['name' => 'Roof', 'kind' => 'building'])->assertStatus(422);
    $this->actingAs($clerk)->postJson("/api/projects/{$roof->id}/cancel", ['reason' => 'No money'])->assertStatus(422);

    // The elder has no project permission: sees their task, the project, and the to-do item; moves it, cannot drop it.
    $this->actingAs($elder)->getJson('/api/my-tasks')->assertOk()->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.project.number', 'GCI-PJ000001');
    $this->actingAs($elder)->getJson('/api/portal')->assertOk()->assertJsonFragment(['label' => 'Your tasks due', 'count' => 1, 'url' => '/my-tasks', 'urgent' => true]);
    expect(collect($this->actingAs($elder)->getJson('/api/shell')->json('menu.tabs'))->pluck('label'))->toContain('Projects');
    $this->actingAs($elder)->getJson("/api/projects/{$roof->id}")->assertOk()->assertJsonPath('can.run', false)
        ->assertJsonPath('tasks.0.can_move', true)->assertJsonPath('tasks.1.can_move', false);
    $this->actingAs($elder)->postJson("/api/project-tasks/{$task}/status", ['status' => 'dropped'])->assertStatus(422);
    $this->actingAs($elder)->postJson("/api/projects/{$roof->id}/updates", ['body' => 'Two quotes in, one to come.', 'task_id' => $task])->assertCreated();
    $this->actingAs($elder)->postJson("/api/projects/{$roof->id}/updates", ['body' => 'About the whole project'])->assertStatus(422);
    $this->actingAs($elder)->postJson("/api/project-tasks/{$task}/status", ['status' => 'done'])->assertOk();
    expect(ProjectTask::query()->find($task)->done_by)->toBe($elder->id);

    $this->actingAs($owner)->getJson("/api/projects/{$roof->id}")->assertJsonPath('can.manage', true)->assertJsonPath('progress', ['done' => 1, 'total' => 2, 'percent' => 50])
        ->assertJsonPath('updates.0.task', 'Get three quotes for roofing sheets');

    // Done is reopened only by whoever manages projects; a cancelled project takes no more work.
    $this->actingAs($clerk)->postJson("/api/projects/{$roof->id}/status", ['status' => 'done'])->assertOk();
    $this->actingAs($clerk)->postJson("/api/projects/{$roof->id}/status", ['status' => 'active'])->assertStatus(422);
    $this->actingAs($owner)->postJson("/api/projects/{$roof->id}/status", ['status' => 'active'])->assertOk();
    $this->actingAs($owner)->postJson("/api/projects/{$roof->id}/cancel", ['reason' => 'Merged with the building fund project'])->assertOk();
    expect(fn () => $projects->addTask($owner, $roof->fresh(), ['title' => 'More']))->toThrow(ProjectException::class, 'cancelled');
    $this->actingAs($elder)->getJson('/api/my-tasks?status=all')->assertJsonCount(0, 'rows');
});

it('keeps a department\'s project to that department, and lists projects past their day', function () {
    ['owner' => $owner, 'district' => $district, 'lamashegu' => $lamashegu] = projectsChurch();
    $youth = app(Departments::class)->add($owner, 'Youth');
    $women = app(Departments::class)->add($owner, 'Women\'s ministry');
    $youthHead = app(StaffService::class)->add($owner, 'Youth Head', 'youth@zoe.test', 'Youth-password-1', 'department_head', Scope::department($district, $youth));
    $womenHead = app(StaffService::class)->add($owner, 'Women Head', 'women@zoe.test', 'Women-password-1', 'department_head', Scope::department($district, $women));

    $this->actingAs($youthHead)->getJson('/api/projects/options')->assertOk()->assertJsonFragment(['department' => 'Youth']);
    $this->actingAs($youthHead)->postJson('/api/projects', ['unit_id' => $lamashegu->id, 'department_id' => $women->id, 'name' => 'Not mine', 'kind' => 'programme'])
        ->assertStatus(422);
    $camp = $this->actingAs($youthHead)->postJson('/api/projects', ['unit_id' => $lamashegu->id, 'department_id' => $youth->id, 'name' => 'Youth camp',
        'kind' => 'programme', 'due_on' => today()->subDay()->toDateString()])->assertCreated()->json('id');
    $this->actingAs($owner)->postJson('/api/projects', ['unit_id' => $lamashegu->id, 'name' => 'Borehole', 'kind' => 'building'])->assertCreated();

    $this->actingAs($youthHead)->getJson('/api/projects')->assertJsonPath('total', 1)->assertJsonPath('rows.0.late', true);
    $this->actingAs($womenHead)->getJson('/api/projects')->assertJsonPath('total', 0);
    $this->actingAs($womenHead)->getJson("/api/projects/{$camp}")->assertNotFound();
    $this->actingAs($owner)->getJson('/api/projects?late=1')->assertJsonPath('total', 1);
    $this->actingAs($youthHead)->getJson('/api/portal')->assertJsonFragment(['label' => 'Projects past the day they were due', 'count' => 1]);

    $csv = $this->actingAs($owner)->get('/api/export/projects?format=csv&status=all')->assertOk()->getContent();
    expect($csv)->toContain('GCI-PJ000001')->toContain('Youth camp')->toContain('Borehole');
    $tasks = $this->actingAs($owner)->get("/api/export/tasks?format=csv&project_id={$camp}")->assertOk()->getContent();
    expect($tasks)->toContain('Project no.');
});
