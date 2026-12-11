<?php

namespace App\Http\Controllers\Api;

use App\Domain\Projects\Projects;
use App\Models\Church;
use App\Models\ChurchUnit;
use App\Models\Department;
use App\Models\Project;
use App\Models\ProjectTask;
use App\Models\ProjectUpdate;
use App\Models\User;
use App\Security\Authorizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Projects and tasks (part 8a): the list, one project with its tasks and updates, and the person's own tasks. */
final class ProjectController
{
    use Concerns;

    public function index(Request $request, Projects $projects): JsonResponse
    {
        $me = $this->me($request);
        $f = $request->validate(['status' => 'nullable|in:open,planned,active,on_hold,done,cancelled,all', 'kind' => 'nullable|string|max:12',
            'q' => 'nullable|string|max:100', 'unit_id' => 'nullable|uuid', 'late' => 'nullable|boolean',
            'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:200', 'all' => 'nullable|boolean']);
        $status = $f['status'] ?? 'open';
        $query = $projects->visible($me)
            ->when($status === 'open', fn ($q) => $q->whereIn('status', Project::OPEN))
            ->when(! in_array($status, ['open', 'all'], true), fn ($q) => $q->where('status', $status))
            ->when($f['kind'] ?? null, fn ($q, $v) => $q->where('kind', $v))
            ->when($f['late'] ?? false, fn ($q) => $q->whereIn('status', Project::OPEN)->whereDate('due_on', '<', today()))
            ->when($f['unit_id'] ?? null, fn ($q, $v) => $q->whereIn('unit_id', MemberController::placesUnder($this->unit($request, $v))))
            ->when($f['q'] ?? null, function ($q, $v) {
                $like = '%'.addcslashes($v, '%_\\').'%';
                $q->where(fn ($w) => $w->where('name', 'ilike', $like)->orWhere('number', 'ilike', $like)->orWhere('description', 'ilike', $like));
            });
        $total = (clone $query)->count();
        $per = ($f['all'] ?? false) ? 5000 : ($f['per_page'] ?? 50);
        $page = ($f['all'] ?? false) ? 1 : ($f['page'] ?? 1);
        $rows = $query->with('unit:id,name', 'department:id,name', 'lead:id,name')
            ->withCount(['tasks as tasks_total' => fn ($t) => $t->where('status', '!=', 'dropped'), 'tasks as tasks_done' => fn ($t) => $t->where('status', 'done')])
            ->orderByRaw('due_on is null')->orderBy('due_on')->orderBy('name')->offset(($page - 1) * $per)->limit($per)->get();

        return response()->json(['rows' => $rows->map(fn (Project $p) => self::row($p) + ['progress' => self::progress((int) $p->tasks_done, (int) $p->tasks_total)]),
            'total' => $total, 'page' => $page, 'per_page' => $per, 'can_start' => $projects->placesToStart($me) !== [],
            'kinds' => Project::KINDS, 'statuses' => Project::STATUSES]);
    }

    /** Where the person may start a project, the departments, and the staff who can lead or do the work. */
    public function options(Request $request, Projects $projects): JsonResponse
    {
        $me = $this->me($request);
        $places = collect($projects->placesToStart($me));
        // A lead without projects.manage still gives out tasks, so they get the staff list too.
        $leads = Authorizer::licensed('projects.view') && Project::query()->where('lead_id', $me->id)->whereIn('status', Project::OPEN)->exists();
        abort_if($places->isEmpty() && ! $leads, 403, 'You may not do that here.');
        $departments = Department::query()->where('church_id', $me->church_id)->where('is_active', true)->orderBy('name')->get(['id', 'name'])->keyBy('id');

        return response()->json([
            'places' => $places->map(fn ($x) => ['unit_id' => $x['unit']->id, 'name' => $x['unit']->name, 'department_id' => $x['department_id'],
                'department' => $x['department_id'] ? $departments[$x['department_id']]?->name : null])->sortBy('name')->values(),
            'departments' => $departments->values(), 'kinds' => Project::KINDS, 'currency' => Church::query()->whereKey($me->church_id)->value('currency'), 'money' => Projects::moneyOn(),
            'staff' => $projects->staff($me)->get(['id', 'name'])->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name]),
        ]);
    }

    public function store(Request $request, Projects $projects): JsonResponse
    {
        $d = $this->projectRules($request) + $request->validate(['unit_id' => 'required|uuid', 'department_id' => 'nullable|uuid']);
        $p = $projects->start($this->me($request), $this->unit($request, $d['unit_id']), $d);

        return response()->json(['id' => $p->id, 'number' => $p->number], 201);
    }

    public function show(Request $request, Projects $projects, Authorizer $authz, string $id): JsonResponse
    {
        $me = $this->me($request);
        $p = $this->project($request, $projects, $id);
        $run = $projects->mayRun($me, $p);
        $tasks = $p->tasks()->with('assignee:id,name', 'finisher:id,name')->orderByRaw("case status when 'doing' then 0 when 'todo' then 1 when 'done' then 2 else 3 end")
            ->orderByRaw('due_on is null')->orderBy('due_on')->orderBy('sort')->get();
        $updates = $p->updates()->with('poster:id,name', 'task:id,title')->latest()->limit(100)->get();

        return response()->json(self::row($p->load('unit:id,name', 'department:id,name', 'lead:id,name')) + [
            'description' => $p->description, 'cancel_reason' => $p->cancel_reason, 'finished_on' => $p->finished_on?->toDateString(),
            'progress' => $p->progress(), 'give_online' => $p->give_online, 'money' => $projects->money($me, $p),
            // Whether the person may open the gifts and cash book behind the figures (the lead may not, without those permissions).
            'money_lists' => ['gifts' => $authz->allows($me, 'giving.view', $projects->place($p)), 'entries' => $authz->allows($me, 'finance.view', $projects->place($p))],
            'tasks' => $tasks->map(fn (ProjectTask $t) => self::taskRow($t) + ['can_move' => $run || $t->assignee_id === $me->id, 'can_drop' => $run]),
            'updates' => $updates->map(fn (ProjectUpdate $u) => ['id' => $u->id, 'body' => $u->body, 'by' => $u->poster?->name, 'at' => $u->created_at->toIso8601String(),
                'task' => $u->task?->title]),
            'statuses' => Project::STATUSES, 'task_statuses' => ProjectTask::STATUSES, 'kinds' => Project::KINDS,
            'can' => ['manage' => $projects->mayManage($me, $p), 'run' => $run, 'open' => in_array($p->status, Project::OPEN, true)],
        ]);
    }

    /**
     * Open projects money recorded at a place can go towards (part 8b): for the gift and cash book forms. Only for
     * someone who records giving or keeps the accounts there; empty unless the licence has giving and projects.
     */
    public function towards(Request $request, Projects $projects, Authorizer $authz): JsonResponse
    {
        $me = $this->me($request);
        $unit = ChurchUnit::query()->where('church_id', $me->church_id)->findOrFail((string) $request->validate(['unit_id' => 'required|uuid'])['unit_id']);
        abort_unless($authz->allows($me, 'giving.record', $unit) || $authz->allows($me, 'finance.manage', $unit), 403, 'You may not record money there.');

        return response()->json(['data' => $projects->towards($unit)->get(['id', 'number', 'name'])
            ->map(fn (Project $p) => ['id' => $p->id, 'number' => $p->number, 'name' => $p->name])]);
    }

    public function update(Request $request, Projects $projects, string $id): JsonResponse
    {
        $projects->update($this->me($request), $this->project($request, $projects, $id), $this->projectRules($request));

        return response()->json(['ok' => true]);
    }

    public function move(Request $request, Projects $projects, string $id): JsonResponse
    {
        $projects->move($this->me($request), $this->project($request, $projects, $id), (string) $request->validate(['status' => 'required|string'])['status']);

        return response()->json(['ok' => true]);
    }

    public function cancel(Request $request, Projects $projects, string $id): JsonResponse
    {
        $projects->cancel($this->me($request), $this->project($request, $projects, $id), (string) $request->validate(['reason' => 'required|string|max:255'])['reason']);

        return response()->json(['ok' => true]);
    }

    public function storeTask(Request $request, Projects $projects, string $id): JsonResponse
    {
        $t = $projects->addTask($this->me($request), $this->project($request, $projects, $id), $this->taskRules($request));

        return response()->json(['id' => $t->id], 201);
    }

    public function updateTask(Request $request, Projects $projects, string $id): JsonResponse
    {
        $projects->updateTask($this->me($request), $this->findTask($request, $projects, $id), $this->taskRules($request));

        return response()->json(['ok' => true]);
    }

    public function moveTask(Request $request, Projects $projects, string $id): JsonResponse
    {
        $projects->moveTask($this->me($request), $this->findTask($request, $projects, $id), (string) $request->validate(['status' => 'required|string'])['status']);

        return response()->json(['ok' => true]);
    }

    public function post(Request $request, Projects $projects, string $id): JsonResponse
    {
        $d = $request->validate(['body' => 'required|string|max:4000', 'task_id' => 'nullable|uuid']);
        $p = $this->project($request, $projects, $id);
        $task = isset($d['task_id']) ? $p->tasks()->findOrFail($d['task_id']) : null;
        $u = $projects->post($this->me($request), $p, $d['body'], $task);

        return response()->json(['id' => $u->id], 201);
    }

    /** The person's own tasks, on any project: open ones first, by the day they are due. */
    public function mine(Request $request, Projects $projects): JsonResponse
    {
        $me = $this->me($request);
        $f = $request->validate(['status' => 'nullable|in:open,done,all', 'all' => 'nullable|boolean']);
        $status = $f['status'] ?? 'open';
        $rows = ProjectTask::query()->where('church_id', $me->church_id)->where('assignee_id', $me->id)
            ->when(! Authorizer::licensed('projects.view'), fn ($q) => $q->whereRaw('false'))
            ->whereHas('project', fn ($p) => $p->where('status', '!=', 'cancelled'))
            ->when($status === 'open', fn ($q) => $q->whereIn('status', ['todo', 'doing']))
            ->when($status === 'done', fn ($q) => $q->where('status', 'done'))
            ->when($status === 'all', fn ($q) => $q->where('status', '!=', 'dropped'))
            ->with('project:id,name,number,status', 'assignee:id,name', 'finisher:id,name')
            ->orderByRaw('due_on is null')->orderBy('due_on')->limit(($f['all'] ?? false) ? 5000 : 500)->get();

        return response()->json(['rows' => $rows->map(fn (ProjectTask $t) => self::taskRow($t) + [
            'project' => ['id' => $t->project_id, 'name' => $t->project->name, 'number' => $t->project->number],
            'can_move' => Authorizer::licensed('projects.view') && in_array($t->project->status, Project::OPEN, true)]), 'task_statuses' => ProjectTask::STATUSES]);
    }

    /** Tasks of one project (for the export). */
    public function tasks(Request $request, Projects $projects, string $id): JsonResponse
    {
        $p = $this->project($request, $projects, $id);

        return response()->json(['project' => self::row($p), 'rows' => $p->tasks()->with('assignee:id,name', 'finisher:id,name')->orderBy('sort')->get()
            ->map(fn (ProjectTask $t) => self::taskRow($t))]);
    }

    private function project(Request $request, Projects $projects, string $id): Project
    {
        return $projects->visible($this->me($request))->findOrFail($id);
    }

    private function findTask(Request $request, Projects $projects, string $id): ProjectTask
    {
        $t = ProjectTask::query()->where('church_id', $this->me($request)->church_id)->findOrFail($id);
        $this->project($request, $projects, $t->project_id);

        return $t;
    }

    private function projectRules(Request $request): array
    {
        return $request->validate(['name' => 'required|string|max:150', 'kind' => 'required|string|max:12', 'description' => 'nullable|string|max:4000',
            'lead_id' => 'nullable|uuid', 'starts_on' => 'nullable|date', 'due_on' => 'nullable|date', 'budget_minor' => 'nullable|integer|min:0', 'give_online' => 'nullable|boolean']);
    }

    private function taskRules(Request $request): array
    {
        return $request->validate(['title' => 'required|string|max:200', 'notes' => 'nullable|string|max:4000', 'assignee_id' => 'nullable|uuid', 'due_on' => 'nullable|date']);
    }

    private static function progress(int $done, int $total): array
    {
        return ['done' => $done, 'total' => $total, 'percent' => $total > 0 ? intdiv(100 * $done, $total) : null];
    }

    /** @return array<string, mixed> */
    private static function row(Project $p): array
    {
        return ['id' => $p->id, 'number' => $p->number, 'name' => $p->name, 'kind' => $p->kind, 'status' => $p->status,
            'unit' => ['id' => $p->unit_id, 'name' => $p->unit?->name], 'department' => $p->department ? ['id' => $p->department_id, 'name' => $p->department->name] : null,
            'lead' => $p->lead ? ['id' => $p->lead_id, 'name' => $p->lead->name] : null, 'starts_on' => $p->starts_on?->toDateString(), 'due_on' => $p->due_on?->toDateString(),
            'late' => $p->due_on !== null && in_array($p->status, Project::OPEN, true) && $p->due_on->lt(today()),
            'budget_minor' => $p->budget_minor, 'currency' => $p->currency];
    }

    /** @return array<string, mixed> */
    private static function taskRow(ProjectTask $t): array
    {
        return ['id' => $t->id, 'title' => $t->title, 'notes' => $t->notes, 'status' => $t->status, 'due_on' => $t->due_on?->toDateString(),
            'late' => $t->due_on !== null && $t->isOpen() && $t->due_on->lt(today()),
            'assignee' => $t->assignee ? ['id' => $t->assignee_id, 'name' => $t->assignee->name] : null,
            'done_at' => $t->done_at?->toIso8601String(), 'done_by' => $t->finisher?->name];
    }
}
