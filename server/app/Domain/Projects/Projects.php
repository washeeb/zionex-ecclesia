<?php

namespace App\Domain\Projects;

use App\Http\Controllers\Api\MemberController;
use App\Models\Church;
use App\Models\ChurchUnit;
use App\Models\Department;
use App\Models\FinanceEntry;
use App\Models\Gift;
use App\Models\Project;
use App\Models\ProjectTask;
use App\Models\ProjectUpdate;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Notifications\ProjectNotice;
use App\Security\Authorizer;
use App\Security\Scope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Throwable;
use ZionEX\Platform\Audit\Recorder;

/**
 * Projects and tasks (part 8a, paid extra `projects`).
 *  - projects.view at a place: see its projects and those of the places under it. Held for one department, only that
 *    department's projects.
 *  - projects.manage there: start projects, change and cancel them, keep their tasks and post updates.
 *  - The project's lead (a member of staff) runs it without that permission: tasks, who does them, updates, and
 *    moving it on (under way, on hold, done). Changing its details or cancelling it is for projects.manage.
 *  - Someone given a task sees it and its project, moves it along and posts updates on it.
 * Nobody holds any of this unless the licence names `projects`.
 */
final class Projects
{
    public function __construct(private readonly Recorder $recorder, private readonly Authorizer $authz) {}

    /** Projects the person may see. */
    public function visible(User $me): Builder
    {
        $q = Project::query()->where('church_id', $me->church_id);
        if (! $me->is_active || ! Authorizer::licensed('projects.view')) {
            return $q->whereRaw('false');
        }
        $places = $this->authz->reach($me, 'projects.view');
        $departments = $me->roleAssignments()->whereNotNull('department_id')->whereNull('group_id')->with('role')->get()
            ->filter(fn (RoleAssignment $a) => $a->role && Authorizer::grants($a->role, 'projects.view'));

        return $q->where(function ($w) use ($me, $places, $departments) {
            $w->whereIn('unit_id', $places)->orWhere('lead_id', $me->id)
                ->orWhereHas('tasks', fn ($t) => $t->where('assignee_id', $me->id));
            foreach ($departments as $a) {
                $unit = ChurchUnit::query()->find($a->unit_id);
                if ($unit) {
                    $w->orWhere(fn ($d) => $d->where('department_id', $a->department_id)->whereIn('unit_id', MemberController::placesUnder($unit)));
                }
            }
        });
    }

    public function mayManage(User $me, Project $p): bool
    {
        return $this->authz->allows($me, 'projects.manage', $this->scope($p));
    }

    /** The lead or a manager: keeps the tasks and moves the project on. */
    public function mayRun(User $me, Project $p): bool
    {
        return ($p->lead_id === $me->id && $me->is_active && Authorizer::licensed('projects.view')) || $this->mayManage($me, $p);
    }

    /** Where a person may start a project: places, and departments there, where they hold projects.manage. @return list<array{unit: ChurchUnit, department_id: ?string}> */
    public function placesToStart(User $me): array
    {
        if (! Authorizer::licensed('projects.manage')) {
            return [];
        }
        $out = [];
        foreach ($me->roleAssignments()->whereNull('group_id')->with('role', 'unit')->get() as $a) {
            if (! $a->role || ! Authorizer::grants($a->role, 'projects.manage') || ! $a->unit) {
                continue;
            }
            foreach (ChurchUnit::query()->whereIn('id', MemberController::placesUnder($a->unit))->where('is_active', true)->get() as $u) {
                $out[$u->id.'|'.$a->department_id] = ['unit' => $u, 'department_id' => $a->department_id];
            }
        }

        return array_values($out);
    }

    /** @param array<string, mixed> $d name, kind, description, lead_id, starts_on, due_on, budget_minor, department_id */
    public function start(User $by, ChurchUnit $at, array $d): Project
    {
        if ($at->church_id !== $by->church_id || ! $at->is_active) {
            throw new ProjectException('Choose an open place for the project.');
        }
        $p = new Project(['church_id' => $by->church_id, 'unit_id' => $at->id, 'created_by' => $by->id,
            'currency' => Church::query()->whereKey($by->church_id)->value('currency') ?: 'GHS', 'department_id' => $this->department($by, $d['department_id'] ?? null)]);
        $p->fill($this->details($by, $d));
        if (! $this->mayManage($by, $p)) {
            throw new ProjectException('You may not start projects there.');
        }

        return $this->recorder->transaction(function () use ($by, $p) {
            $this->recorder->save($by->actor(), $p, 'project.started');
            $this->tellLead($by, $p, null);

            return $p;
        });
    }

    public function update(User $by, Project $p, array $d): Project
    {
        $this->mustManage($by, $p);
        $this->mustBeOpen($p);
        $before = $p->lead_id;
        $p->fill($this->details($by, $d));

        return $this->recorder->transaction(function () use ($by, $p, $before) {
            $this->recorder->save($by->actor(), $p, 'project.updated');
            $this->tellLead($by, $p, $before);

            return $p;
        });
    }

    /** Planned → under way → on hold → done; a done project can be opened again by whoever manages it. */
    public function move(User $by, Project $p, string $status): Project
    {
        if (! in_array($status, ['planned', 'active', 'on_hold', 'done'], true)) {
            throw new ProjectException('Choose planned, under way, on hold or done.');
        }
        if ($p->status === 'cancelled') {
            throw new ProjectException('This project is cancelled.');
        }
        if ($p->status === 'done' ? ! $this->mayManage($by, $p) : ! $this->mayRun($by, $p)) {
            throw new ProjectException('You may not do that here.');
        }
        if ($status === $p->status) {
            return $p;
        }
        $p->fill(['status' => $status, 'finished_on' => $status === 'done' ? today()->toDateString() : null]);
        if ($status === 'active' && $p->starts_on === null) {
            $p->starts_on = today()->toDateString();
        }

        return $this->recorder->save($by->actor(), $p, 'project.'.$status);
    }

    public function cancel(User $by, Project $p, string $reason): Project
    {
        $this->mustManage($by, $p);
        if ($p->status === 'cancelled') {
            throw new ProjectException('This project is already cancelled.');
        }
        $reason = trim($reason);
        if (mb_strlen($reason) < 3) {
            throw new ProjectException('Say why it is cancelled.');
        }
        $p->fill(['status' => 'cancelled', 'cancel_reason' => mb_substr($reason, 0, 255)]);

        return $this->recorder->save($by->actor(), $p, 'project.cancelled', $p->cancel_reason);
    }

    // ---- Tasks ------------------------------------------------------------------------------------------------------

    /** @param array<string, mixed> $d title, notes, assignee_id, due_on */
    public function addTask(User $by, Project $p, array $d): ProjectTask
    {
        $this->mustRun($by, $p);
        $this->mustBeOpen($p);
        $t = new ProjectTask(['church_id' => $p->church_id, 'project_id' => $p->id, 'created_by' => $by->id, 'sort' => (int) $p->tasks()->max('sort') + 1]
            + $this->task($by, $d));

        return $this->recorder->transaction(function () use ($by, $p, $t) {
            $this->recorder->save($by->actor(), $t, 'project_task.added');
            $this->tellAssignee($by, $p, $t, null);

            return $t;
        });
    }

    public function updateTask(User $by, ProjectTask $t, array $d): ProjectTask
    {
        $p = $t->project;
        $this->mustRun($by, $p);
        $this->mustBeOpen($p);
        $before = $t->assignee_id;
        $t->fill($this->task($by, $d));

        return $this->recorder->transaction(function () use ($by, $p, $t, $before) {
            $this->recorder->save($by->actor(), $t, 'project_task.updated');
            $this->tellAssignee($by, $p, $t, $before);

            return $t;
        });
    }

    /** To do, being done, done or dropped. Whoever runs the project, or the person given the task (not dropping it). */
    public function moveTask(User $by, ProjectTask $t, string $status): ProjectTask
    {
        $p = $t->project;
        if (! array_key_exists($status, ProjectTask::STATUSES)) {
            throw new ProjectException('Choose to do, being done, done or dropped.');
        }
        $run = $this->mayRun($by, $p);
        if (! $run && ! ($t->assignee_id === $by->id && $status !== 'dropped' && Authorizer::licensed('projects.view'))) {
            throw new ProjectException('You may not do that here.');
        }
        $this->mustBeOpen($p);
        if ($status === $t->status) {
            return $t;
        }
        $t->fill(['status' => $status, 'done_at' => $status === 'done' ? now() : null, 'done_by' => $status === 'done' ? $by->id : null]);

        return $this->recorder->save($by->actor(), $t, 'project_task.'.$status);
    }

    // ---- Updates ----------------------------------------------------------------------------------------------------

    public function post(User $by, Project $p, string $body, ?ProjectTask $task = null): ProjectUpdate
    {
        if ($task && $task->project_id !== $p->id) {
            throw new ProjectException('That task is not part of this project.');
        }
        if (! $this->mayRun($by, $p) && ! ($task && $task->assignee_id === $by->id && Authorizer::licensed('projects.view'))) {
            throw new ProjectException('You may not do that here.');
        }
        $body = trim($body);
        if ($body === '') {
            throw new ProjectException('Write what has happened.');
        }

        return $this->recorder->save($by->actor(), new ProjectUpdate(['church_id' => $p->church_id, 'project_id' => $p->id, 'task_id' => $task?->id,
            'body' => mb_substr($body, 0, 4000), 'posted_by' => $by->id]), 'project.update_posted');
    }

    // ---- Money (part 8b) ---------------------------------------------------------------------------------------------

    /** Whether money can be linked to projects at all: both paid extras in the licence. */
    public static function moneyOn(): bool
    {
        return Authorizer::licensed('projects.view') && Authorizer::licensed('giving.view');
    }

    /** Open projects money at this place can go towards: those at the place itself or at a place above it. */
    public function towards(ChurchUnit $at): Builder
    {
        return Project::query()->where('church_id', $at->church_id)->whereIn('status', Project::OPEN)
            ->whereIn('unit_id', self::moneyOn() ? $this->authz->lineage($at) : [])->orderBy('name');
    }

    /** The project money at this place is for, checked: open, and at the place or above it. Null for none. */
    public function forMoney(?string $id, ChurchUnit $at): ?Project
    {
        if ($id === null || $id === '') {
            return null;
        }
        if (! self::moneyOn()) {
            throw new ProjectException('Linking money to projects needs both giving and projects in the licence.');
        }
        $p = Project::query()->where('church_id', $at->church_id)->find($id);
        if (! $p || ! in_array($p->status, Project::OPEN, true)) {
            throw new ProjectException('Choose an open project.');
        }
        if (! in_array($p->unit_id, $this->authz->lineage($at), true)) {
            throw new ProjectException("{$p->name} is not a project of {$at->name} or a place above it.");
        }

        return $p;
    }

    /** The project's whole place (for permission checks). */
    public function place(Project $p): ChurchUnit
    {
        return $this->scope($p)->unit;
    }

    /**
     * Given towards it (gifts, reversals included), other income for it, and spent on it (posted cash book entries).
     * For those who run or manage it, or see giving or the accounts at its place.
     *
     * @return array{given_minor: int, income_minor: int, spent_minor: int, waiting_minor: int}|null
     */
    public function money(User $me, Project $p): ?array
    {
        $unit = $this->scope($p)->unit;
        if (! self::moneyOn() || ! ($this->mayRun($me, $p) || $this->authz->allows($me, 'giving.view', $unit) || $this->authz->allows($me, 'finance.view', $unit))) {
            return null;
        }
        $entries = FinanceEntry::query()->where('project_id', $p->id);

        return ['given_minor' => (int) Gift::query()->where('project_id', $p->id)->sum('amount_minor'),
            'income_minor' => (int) (clone $entries)->where('status', 'posted')->where('kind', 'income')->sum('amount_minor'),
            'spent_minor' => (int) -(clone $entries)->where('status', 'posted')->where('kind', 'expense')->sum('amount_minor'),
            'waiting_minor' => (int) -(clone $entries)->where('status', 'waiting')->sum('amount_minor')];
    }

    /** Staff who can be given a project or a task: anyone with an open account in the church. */
    public function staff(User $me): Builder
    {
        return User::query()->where('church_id', $me->church_id)->where('is_active', true)->orderBy('name');
    }

    // ---- Helpers ----------------------------------------------------------------------------------------------------

    private function scope(Project $p): Scope
    {
        // The whole place, never a trimmed copy loaded for a list (the check needs its church and its place above).
        $unit = $p->unit?->church_id ? $p->unit : ChurchUnit::query()->findOrFail($p->unit_id);

        return $p->department_id ? new Scope($unit, $p->department_id) : Scope::place($unit);
    }

    private function details(User $by, array $d): array
    {
        $name = trim((string) ($d['name'] ?? ''));
        if ($name === '') {
            throw new ProjectException('Give the project a name.');
        }
        $kind = (string) ($d['kind'] ?? 'other');
        if (! array_key_exists($kind, Project::KINDS)) {
            throw new ProjectException('Choose what kind of project it is.');
        }
        $starts = $this->day($d['starts_on'] ?? null);
        $due = $this->day($d['due_on'] ?? null);
        if ($starts && $due && $due < $starts) {
            throw new ProjectException('It cannot be due before it starts.');
        }
        $budget = $d['budget_minor'] ?? null;
        if ($budget !== null && (! is_numeric($budget) || (int) $budget < 0)) {
            throw new ProjectException('The budget is an amount from 0, or leave it empty.');
        }

        return ['name' => mb_substr($name, 0, 150), 'kind' => $kind, 'description' => trim((string) ($d['description'] ?? '')) ?: null,
            'lead_id' => $this->person($by, $d['lead_id'] ?? null)?->id, 'starts_on' => $starts, 'due_on' => $due,
            'budget_minor' => $budget === null ? null : (int) $budget, 'give_online' => (bool) ($d['give_online'] ?? false)];
    }

    private function task(User $by, array $d): array
    {
        $title = trim((string) ($d['title'] ?? ''));
        if ($title === '') {
            throw new ProjectException('Say what the task is.');
        }

        return ['title' => mb_substr($title, 0, 200), 'notes' => trim((string) ($d['notes'] ?? '')) ?: null,
            'assignee_id' => $this->person($by, $d['assignee_id'] ?? null)?->id, 'due_on' => $this->day($d['due_on'] ?? null)];
    }

    private function person(User $by, ?string $id): ?User
    {
        if ($id === null || $id === '') {
            return null;
        }
        $u = User::query()->where('church_id', $by->church_id)->find($id);
        if (! $u || ! $u->is_active) {
            throw new ProjectException('Choose someone on the staff whose account is open.');
        }

        return $u;
    }

    private function department(User $by, ?string $id): ?string
    {
        if ($id === null || $id === '') {
            return null;
        }
        $d = Department::query()->where('church_id', $by->church_id)->where('is_active', true)->find($id);
        if (! $d) {
            throw new ProjectException('Choose an open department.');
        }

        return $d->id;
    }

    private function day(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse((string) $v)->toDateString();
        } catch (Throwable) {
            throw new ProjectException('Check the date.');
        }
    }

    private function mustManage(User $by, Project $p): void
    {
        if (! $this->mayManage($by, $p)) {
            throw new ProjectException('You may not do that here.');
        }
    }

    private function mustRun(User $by, Project $p): void
    {
        if (! $this->mayRun($by, $p)) {
            throw new ProjectException('You may not do that here.');
        }
    }

    private function mustBeOpen(Project $p): void
    {
        if (! in_array($p->status, Project::OPEN, true)) {
            throw new ProjectException('This project is '.strtolower(Project::STATUSES[$p->status]).'. Open it again first.');
        }
    }

    private function tellLead(User $by, Project $p, ?string $before): void
    {
        if ($p->lead_id && $p->lead_id !== $before && $p->lead_id !== $by->id) {
            User::query()->find($p->lead_id)?->notify(new ProjectNotice('A project for you to lead', "{$by->name} asked you to lead {$p->name} ({$p->number}).", "/projects/{$p->id}"));
        }
    }

    private function tellAssignee(User $by, Project $p, ProjectTask $t, ?string $before): void
    {
        if ($t->assignee_id && $t->assignee_id !== $before && $t->assignee_id !== $by->id) {
            $due = $t->due_on ? ' by '.$t->due_on->format('j M') : '';
            User::query()->find($t->assignee_id)?->notify(new ProjectNotice('A task for you', "{$by->name} gave you \"{$t->title}\" on {$p->name}{$due}.", '/my-tasks'));
        }
    }
}
