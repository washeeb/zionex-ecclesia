<?php

namespace App\Http\Controllers\Api;

use App\Models\FollowUp;
use App\Models\Member;
use App\Support\Spreadsheet;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use ZionEX\Platform\Audit\AuditLog;

/**
 * Export, as on every ZionEX list: what the list shows, as Excel (.xlsx) or CSV. Each list is read through its own
 * screen's controller, so an export never shows more than the screen would; exporting is written to the audit trail.
 */
final class ExportController
{
    use Concerns;

    private const AUDIT_ROWS = 10000;

    public function __invoke(Request $request, string $list): Response
    {
        $format = $request->validate(['format' => 'required|in:xlsx,csv'])['format'];
        [$title, $headers, $rows] = match ($list) {
            'members' => $this->members($request),
            'followups' => $this->followUps($request),
            'services' => $this->services($request),
            'absent' => $this->absent($request),
            'staff' => $this->staff($request),
            'places' => $this->places($request),
            'departments' => $this->departments($request),
            'groups' => $this->groups($request),
            'ministries' => $this->ministries($request),
            'leaders' => $this->leaders($request),
            'events' => $this->events($request),
            'registrations' => $this->eventRegistrations($request),
            'songs' => $this->songs($request),
            'rota' => $this->rota($request),
            'roles' => $this->roles($request),
            'audit' => $this->audit($request),
            default => abort(404),
        };
        DB::transaction(fn () => app(AuditLog::class)->recordRef($this->me($request)->actor(), 'export.made', 'list', null,
            ['list' => [null, $list], 'format' => [null, $format], 'rows' => [null, count($rows)]]));

        $name = str($title)->slug().'-'.now()->format('Y-m-d');
        $body = $format === 'csv' ? Spreadsheet::csv($headers, $rows) : Spreadsheet::xlsx($title, $headers, $rows);

        return response($body, 200, [
            'Content-Type' => $format === 'csv' ? 'text/csv; charset=UTF-8' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => "attachment; filename=\"{$name}.{$format}\"",
            'Cache-Control' => 'no-store',
        ]);
    }

    /** Who serves in each department, with the list's filters. */
    private function ministries(Request $request): array
    {
        $request->merge(['all' => true]);
        $rows = collect($this->read(GroupController::class, 'ministries', $request)['rows'])
            ->map(fn ($d) => [$d['department']['name'], $d['unit'], $d['member']['reference'], $d['member']['name'], $d['member']['phone'] ?? '', $d['role_label'],
                $d['joined_on']])->all();

        return ['Ministries', ['Department', 'Place', 'No.', 'Name', 'Phone', 'Role', 'Since'], $rows];
    }

    /** Events in the calendar, as the list shows them. */
    private function events(Request $request): array
    {
        $request->merge(['all' => true]);
        $rows = collect($this->read(EventController::class, 'index', $request)['rows'])
            ->map(fn ($e) => [substr($e['starts_at'], 0, 16), $e['title'], $e['unit']['name'], $e['venue'] ?? '', ucfirst($e['status']),
                $e['registration'] ? $e['taken'] : '', $e['capacity'] ?? '', $e['waiting'] ?: ''])->all();

        return ['Events', ['Starts', 'Event', 'Place', 'Venue', 'Status', 'Registered', 'Capacity', 'Waiting'], $rows];
    }

    /** Who registered for one event (?event=<id>), with payment and check-in. */
    private function eventRegistrations(Request $request): array
    {
        $id = (string) $request->validate(['event' => 'required|uuid'])['event'];
        $request->merge(['all' => true]);
        $rows = collect(App::call([app(EventController::class), 'registrations'], ['request' => $request, 'id' => $id])->getData(true)['rows'])
            ->map(fn ($r) => [$r['reference'], $r['name'], $r['phone'] ?? '', $r['ticket']['name'], $r['seats'], ucfirst($r['status']),
                $r['amount_minor'] ? number_format($r['amount_minor'] / 100, 2, '.', '') : '', $r['receipt_no'] ?? '', $r['paid_by'] ?? '',
                $r['checked_in_at'] ? substr($r['checked_in_at'], 11, 5) : ''])->all();

        return ['Registrations', ['No.', 'Name', 'Phone', 'Ticket', 'Seats', 'Status', 'Amount', 'Receipt', 'Paid by', 'Came in'], $rows];
    }

    /** The song library. */
    private function songs(Request $request): array
    {
        $request->merge(['all' => true]);
        $rows = collect($this->read(PlanningController::class, 'songs', $request)['rows'])
            ->map(fn ($s) => [$s['title'], $s['author'] ?? '', $s['song_key'] ?? '', $s['language'] ?? '', $s['uses'], $s['last_used'] ?? '', $s['is_active'] ? '' : 'No longer sung'])->all();

        return ['Songs', ['Title', 'Author', 'Key', 'Language', 'Times used', 'Last used', ''], $rows];
    }

    /** One rota (?rota=<id>): who serves on which day, from the day asked (?from=) for 13 weeks. */
    private function rota(Request $request): array
    {
        $id = (string) $request->validate(['rota' => 'required|uuid'])['rota'];
        $data = App::call([app(PlanningController::class), 'showRota'], ['request' => $request, 'id' => $id])->getData(true);
        $rows = [];
        foreach ($data['days'] as $day) {
            foreach ($day['slots'] as $s) {
                $rows[] = [$day['on'], $s['member']['name'], $s['member']['phone'] ?? '', $s['duty'] ?? '', $data['statuses'][$s['status']] ?? $s['status']];
            }
        }

        return ['Rota', ['Day', 'Name', 'Phone', 'Duty', 'Status'], $rows];
    }

    /** Leaders of groups and departments. */
    private function leaders(Request $request): array
    {
        $rows = collect($this->read(GroupController::class, 'leaders', $request))
            ->map(fn ($l) => [$l['what'] === 'group' ? 'Group' : 'Department', $l['name'], $l['unit'], $l['role'], $l['member']['name'], $l['member']['phone'] ?? '',
                $l['member']['email'] ?? ''])->all();

        return ['Leaders', ['Of', 'Name', 'Place', 'Role', 'Leader', 'Phone', 'E-mail'], $rows];
    }

    /** The JSON a screen's own controller gives this person. */
    private function read(string $controller, string $method, Request $request): array
    {
        return App::call([app($controller), $method], ['request' => $request])->getData(true);
    }

    /** The members list with its filters, every page (up to the list's limit). */
    private function members(Request $request): array
    {
        $request->merge(['all' => true]);
        $statuses = Member::STATUSES;
        $rows = collect($this->read(MemberController::class, 'index', $request)['rows'])
            ->map(fn ($m) => [$m['reference'], $m['last_name'], $m['first_name'], $m['other_names'] ?? '', ucfirst($m['gender'] ?? ''), $m['date_of_birth'] ?? '',
                $m['phone'] ?? '', $m['email'] ?? '', $m['unit']['name'], $m['stage']['name'], $m['household']['name'] ?? '', $statuses[$m['status']] ?? $m['status'],
                $m['first_visit_on'] ?? ''])->all();

        return ['Members', ['No.', 'Last name', 'First name', 'Other names', 'Gender', 'Date of birth', 'Phone', 'E-mail', 'Assembly', 'Stage', 'Household', 'Status',
            'First visit'], $rows];
    }

    /** Services with their figures, with the list's filters. */
    private function services(Request $request): array
    {
        $request->merge(['all' => true]);
        $rows = collect($this->read(ServiceController::class, 'index', $request)['rows'])
            ->map(fn ($s) => [$s['held_on'], $s['starts_at'] ?? '', $s['name'], $s['unit']['name'], $s['checked_in'], $s['first_timers'], $s['children'],
                $s['headcount_adults'] ?? '', $s['headcount_children'] ?? '', $s['status'] === 'open' ? 'Open' : 'Closed'])->all();

        return ['Services', ['Date', 'Time', 'Service', 'Assembly', 'Checked in', 'First-timers', 'Children', 'Headcount adults', 'Headcount children', 'Status'], $rows];
    }

    /** Members not seen for some weeks. */
    private function absent(Request $request): array
    {
        $data = $this->read(ServiceController::class, 'absent', $request);
        $rows = collect($data['rows'])->map(fn ($m) => [$m['reference'], $m['name'], $m['phone'] ?? '', $m['unit'], $m['stage'], $m['last_seen']])->all();

        return ["Not seen for {$data['weeks']} weeks", ['No.', 'Name', 'Phone', 'Assembly', 'Stage', 'Last seen'], $rows];
    }

    private function followUps(Request $request): array
    {
        $kinds = FollowUp::KINDS;
        $rows = collect($this->read(FollowUpController::class, 'index', $request))
            ->map(fn ($f) => [$f['due_on'], $kinds[$f['kind']] ?? $f['kind'], $f['member']['name'], $f['member']['reference'], $f['member']['phone'] ?? '',
                $f['member']['unit'], $f['assignee']['name'] ?? '', ucfirst($f['status']), $f['outcome'] ?? ''])->all();

        return ['Follow-ups', ['Due', 'What', 'Who', 'No.', 'Phone', 'Assembly', 'Given to', 'Status', 'What came of it'], $rows];
    }

    private function staff(Request $request): array
    {
        $rows = collect($this->read(StaffController::class, 'index', $request))
            ->map(fn ($u) => [$u['name'], $u['email'], $u['phone'] ?? '', collect($u['roles'])->map(fn ($r) => $r['name'].' · '.$r['unit']['name']
                .($r['department'] ? ' · '.$r['department']['name'] : '').($r['group'] ? ' · '.$r['group']['name'] : ''))->implode('; '),
                $u['is_active'] ? 'Open' : 'Closed', $u['two_step'] ? implode(', ', $u['two_step']) : ($u['passkeys'] ? 'Passkey' : 'None'),
                $u['last_signed_in_at'] ?? ''])->all();

        return ['Staff', ['Name', 'E-mail', 'Phone', 'Roles', 'Account', 'Second step', 'Last signed in'], $rows];
    }

    private function places(Request $request): array
    {
        $units = collect($this->read(StructureController::class, 'index', $request))->filter(fn ($u) => $u['can_view']);
        $byId = $units->keyBy('id');
        $levels = config('zoe.levels');
        $rows = $units->map(fn ($u) => [$u['name'], $u['code'], $levels[$u['level']] ?? $u['level'], $u['parent_id'] ? ($byId[$u['parent_id']]['name'] ?? '') : '',
            $u['is_active'] ? 'Open' : 'Closed'])->values()->all();

        return ['Places', ['Name', 'Code', 'Level', 'Under', 'Status'], $rows];
    }

    private function departments(Request $request): array
    {
        $rows = collect($this->read(DepartmentController::class, 'index', $request)['departments'])
            ->map(fn ($d) => [$d['name'], $d['code'], $d['is_active'] ? 'Open' : 'Closed'])->all();

        return ['Departments', ['Name', 'Code', 'Status'], $rows];
    }

    private function groups(Request $request): array
    {
        $rows = collect($this->read(DepartmentController::class, 'groups', $request))
            ->map(fn ($g) => [$g['name'], ucfirst($g['kind']), $g['unit']['name'], $g['department']['name'] ?? '', $g['is_active'] ? 'Open' : 'Closed'])->all();

        return ['Groups', ['Name', 'Kind', 'Meets at', 'Department', 'Status'], $rows];
    }

    private function roles(Request $request): array
    {
        $data = $this->read(RoleController::class, 'index', $request);
        $labels = collect($data['permissions'])->pluck('label', 'key');
        $rows = collect($data['roles'])->map(fn ($r) => [$r['name'], $data['scopes'][$r['scope']] ?? $r['scope'],
            $r['permissions'] === ['*'] ? 'Everything' : collect($r['permissions'])->map(fn ($p) => $labels[$p] ?? $p)->implode('; '),
            $r['two_step_required'] ? 'Yes' : 'No', $r['is_system'] ? 'Standard' : 'Church\'s own', $r['is_active'] ? 'Open' : 'Closed'])->all();

        return ['Roles', ['Role', 'Held for', 'May', 'Second step', 'Kind', 'Status'], $rows];
    }

    private function audit(Request $request): array
    {
        $this->must($request, 'audit.view');
        $f = $request->validate(['action' => 'nullable|string|max:100', 'from' => 'nullable|date', 'to' => 'nullable|date']);
        $rows = DB::table('audit_events')->where('tenant_id', $this->me($request)->church_id)
            ->when($f['action'] ?? null, fn ($q, $v) => $q->where('action', 'like', str_replace(['%', '_'], ['\%', '\_'], $v).'%'))
            ->when($f['from'] ?? null, fn ($q, $v) => $q->where('occurred_at', '>=', $v))
            ->when($f['to'] ?? null, fn ($q, $v) => $q->where('occurred_at', '<', date('Y-m-d', strtotime($v.' +1 day'))))
            ->orderByDesc('seq')->limit(self::AUDIT_ROWS)
            ->get(['seq', 'occurred_at', 'actor_name', 'source', 'ip', 'action', 'subject_type', 'changes', 'reason'])
            ->map(fn ($r) => [(int) $r->seq, $r->occurred_at.' UTC', $r->actor_name, $r->source, $r->ip ?? '', $r->action, class_basename($r->subject_type ?? ''),
                collect(json_decode($r->changes ?? '[]', true))->reject(fn ($v, $k) => $k === 'id' || str_ends_with($k, '_id'))
                    ->map(fn ($v, $k) => is_array($v) && count($v) === 2 && array_is_list($v) ? "{$k}: ".json_encode($v[0]).' → '.json_encode($v[1]) : "{$k}: ".json_encode($v))
                    ->implode('; '), $r->reason ?? ''])->all();

        return ['Audit trail', ['No.', 'When', 'Who', 'From', 'IP address', 'What', 'Record', 'Details', 'Reason'], $rows];
    }
}
