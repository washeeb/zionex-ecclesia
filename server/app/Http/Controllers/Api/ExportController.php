<?php

namespace App\Http\Controllers\Api;

use App\Models\FinanceEntry;
use App\Models\FollowUp;
use App\Models\Gift;
use App\Models\Member;
use App\Models\ProjectTask;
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
            'gifts' => $this->gifts($request),
            'pledges' => $this->pledges($request),
            'cashbook' => $this->cashBook($request),
            'onlinepayments' => $this->onlinePayments($request),
            'receipts' => $this->receipts($request),
            'projects' => $this->projects($request),
            'tasks' => $this->projectTasks($request),
            'property' => $this->property($request),
            'lent' => $this->propertyLoans($request),
            'supplies' => $this->supplies($request),
            'stockmoves' => $this->supplyMoves($request),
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

    /** Gifts with the list's filters (part 7d). Amounts as numbers, so Excel can add them up. */
    private function gifts(Request $request): array
    {
        $request->merge(['all' => true]);
        $labels = Gift::LABELS;
        $rows = collect($this->read(GivingController::class, 'index', $request)['rows'])
            ->map(fn ($g) => [$g['given_on'], $g['receipt_no'] ?? '', $g['giver'], $g['member']['number'] ?? '', $g['fund']['name'], $g['unit']['name'],
                round($g['amount_minor'] / 100, 2), $g['currency'], $labels[$g['method']] ?? $g['method'], $g['reference'] ?? '', $g['reverses_id'] ? 'Reversal' : '',
                $g['by'] ?? '', $g['note'] ?? ''])->all();

        return ['Gifts', ['Date', 'Receipt', 'From', 'Member no.', 'Fund', 'Place', 'Amount', 'Currency', 'How', 'Reference', '', 'Recorded by', 'Note'], $rows];
    }

    private function pledges(Request $request): array
    {
        $request->merge(['all' => true]);
        $rows = collect($this->read(GivingController::class, 'pledges', $request)['rows'])
            ->map(fn ($p) => [$p['member']['name'], $p['fund']['name'], round($p['amount_minor'] / 100, 2), round($p['given_minor'] / 100, 2),
                round(max(0, $p['amount_minor'] - $p['given_minor']) / 100, 2), $p['currency'], $p['pledged_on'], $p['due_on'] ?? '', ucfirst($p['status']), $p['note'] ?? ''])->all();

        return ['Pledges', ['Member', 'Fund', 'Pledged', 'Given', 'Still to give', 'Currency', 'Pledged on', 'Due', 'Status', 'Note'], $rows];
    }

    /** The cash book with its filters: money in and out in their own columns. */
    private function cashBook(Request $request): array
    {
        $request->merge(['all' => true]);
        $kinds = FinanceEntry::KINDS;
        $rows = collect($this->read(FinanceController::class, 'index', $request)['rows'])
            ->map(fn ($e) => [$e['voucher_no'] ?? '', $e['on'], $kinds[$e['kind']] ?? $e['kind'], $e['category']['name'] ?? '', $e['account']['name'], $e['unit']['name'], $e['party'] ?? '',
                $e['reference'] ?? '', $e['amount_minor'] > 0 ? round($e['amount_minor'] / 100, 2) : '', $e['amount_minor'] < 0 ? round(-$e['amount_minor'] / 100, 2) : '',
                $e['currency'], ucfirst($e['status']), $e['by'] ?? '', $e['note'] ?? ''])->all();

        return ['Cash book', ['Voucher', 'Date', 'Kind', 'Category', 'Account', 'Place', 'Who', 'Reference', 'In', 'Out', 'Currency', 'Status', 'Entered by', 'Note'], $rows];
    }

    private function onlinePayments(Request $request): array
    {
        $request->merge(['all' => true]);
        $rows = collect($this->read(PaymentController::class, 'index', $request)['rows'])
            ->map(fn ($p) => [substr($p['at'], 0, 16), $p['what'], $p['unit'] ?? '', $p['name'], round($p['amount_minor'] / 100, 2), $p['currency'], $p['status_label'],
                $p['receipt_no'] ?? '', $p['reference'], $p['provider'], $p['provider_ref'] ?? '', $p['channel'] ?? '', $p['status_note'] ?? ''])->all();

        return ['Online payments', ['When', 'For', 'Place', 'From', 'Amount', 'Currency', 'State', 'Receipt', 'Reference', 'Provider', 'Provider ref.', 'Paid by', 'Note'], $rows];
    }

    private function receipts(Request $request): array
    {
        $request->merge(['all' => true]);
        $rows = collect($this->read(ReceiptController::class, 'index', $request)['rows'])
            ->map(fn ($r) => [substr($r['at'], 0, 16), $r['kind_label'], $r['what'], $r['to'] ?? '', $r['channel'], $r['status_label'], $r['note'] ?? '', $r['by']])->all();

        return ['Receipts sent', ['When', 'What', 'Receipt or year', 'To', 'By', 'State', 'Note', 'Asked by'], $rows];
    }

    /** The JSON a screen's own controller gives this person. */
    private function projects(Request $request): array
    {
        $request->merge(['all' => true]);
        $data = $this->read(ProjectController::class, 'index', $request);
        $rows = collect($data['rows'])->map(fn ($p) => [$p['number'], $p['name'], $data['kinds'][$p['kind']] ?? $p['kind'], $data['statuses'][$p['status']] ?? $p['status'],
            $p['unit']['name'], $p['department']['name'] ?? '', $p['lead']['name'] ?? '', $p['starts_on'] ?? '', $p['due_on'] ?? '',
            $p['budget_minor'] !== null ? round($p['budget_minor'] / 100, 2) : '', $p['currency'], $p['progress']['done'], $p['progress']['total']])->all();

        return ['Projects', ['No.', 'Project', 'Kind', 'Status', 'Place', 'Department', 'Lead', 'Starts', 'Due', 'Budget', 'Currency', 'Tasks done', 'Tasks'], $rows];
    }

    /** One project's tasks (project_id), or the person's own (no project_id). */
    private function projectTasks(Request $request): array
    {
        $id = $request->validate(['project_id' => 'nullable|uuid'])['project_id'] ?? null;
        $request->merge(['all' => true, 'status' => $id ? null : 'all']);
        $data = $id ? App::call([app(ProjectController::class), 'tasks'], ['request' => $request, 'id' => $id])->getData(true)
            : $this->read(ProjectController::class, 'mine', $request);
        $labels = ProjectTask::STATUSES;
        $rows = collect($data['rows'])->map(fn ($t) => [$t['project']['number'] ?? $data['project']['number'], $t['project']['name'] ?? $data['project']['name'], $t['title'],
            $t['assignee']['name'] ?? '', $t['due_on'] ?? '', $labels[$t['status']] ?? $t['status'], $t['done_by'] ?? '', $t['notes'] ?? ''])->all();

        return [$id ? 'Project tasks' : 'My tasks', ['Project no.', 'Project', 'Task', 'Given to', 'Due', 'Status', 'Done by', 'Notes'], $rows];
    }

    private function property(Request $request): array
    {
        $request->merge(['all' => true]);
        $data = $this->read(PropertyController::class, 'index', $request);
        $rows = collect($data['rows'])->map(fn ($a) => [$a['number'], $a['name'], $data['kinds'][$a['kind']] ?? $a['kind'], $data['statuses'][$a['status']] ?? $a['status'],
            $data['conditions'][$a['condition']] ?? $a['condition'], $a['unit']['name'], $a['department']['name'] ?? '', $a['location'] ?? '', $a['keeper']['name'] ?? '',
            $a['serial_no'] ?? '', $a['bought_on'] ?? '', $a['cost_minor'] !== null ? round($a['cost_minor'] / 100, 2) : '',
            $a['book_minor'] !== null ? round($a['book_minor'] / 100, 2) : '', $a['currency'], $a['loan']['borrower'] ?? '', $a['loan']['due_on'] ?? ''])->all();

        return ['Property register', ['No.', 'Item', 'Kind', 'Status', 'Condition', 'Place', 'Department', 'Kept at', 'Kept by', 'Serial no.', 'Bought', 'Cost',
            'Book value', 'Currency', 'Lent to', 'Due back'], $rows];
    }

    private function propertyLoans(Request $request): array
    {
        $request->merge(['all' => true]);
        $data = $this->read(PropertyController::class, 'loans', $request);
        $rows = collect($data['rows'])->map(fn ($l) => [$l['asset']['number'], $l['asset']['name'], $l['asset']['place'] ?? '', $l['borrower'], $l['phone'] ?? '',
            $l['out_on'], $l['due_on'] ?? '', $l['returned_on'] ?? '', $l['returned_condition'] ?? '', $l['lent_by'] ?? '', $l['note'] ?? ''])->all();

        return ['Property lent out', ['No.', 'Item', 'Place', 'Lent to', 'Phone', 'Out', 'Due back', 'Returned', 'Condition back', 'Lent by', 'Note'], $rows];
    }

    private function supplies(Request $request): array
    {
        $request->merge(['all' => true]);
        $data = $this->read(SupplyController::class, 'index', $request);
        $rows = collect($data['rows'])->map(fn ($i) => [$i['name'], $i['unit']['name'], $i['department']['name'] ?? '', $i['location'] ?? '', $i['on_hand'], $i['measure'],
            $i['unit_cost_minor'] !== null ? round($i['unit_cost_minor'] / 100, 2) : '', round($i['value_minor'] / 100, 2), $data['currency'], $i['low_at'] ?? '', $i['low'] ? 'Yes' : ''])->all();

        return ['Supplies', ['Supply', 'Place', 'Department', 'Kept at', 'On hand', 'Counted in', 'Average cost', 'Value', 'Currency', 'Warn at', 'Running low'], $rows];
    }

    private function supplyMoves(Request $request): array
    {
        $data = $this->read(SupplyController::class, 'moves', $request);
        $rows = collect($data['rows'])->map(fn ($m) => [$m['on'], $m['item'], $m['place'] ?? '', $data['kinds'][$m['kind']] ?? $m['kind'], $m['quantity'], $m['measure'],
            $m['cost_minor'] !== null ? round($m['cost_minor'] / 100, 2) : '', round($m['value_minor'] / 100, 2), $m['party'] ?? '', $m['reference'] ?? '', $m['note'] ?? '', $m['by'] ?? ''])->all();

        return ['Stock moves', ['Date', 'Supply', 'Place', 'What', 'Quantity', 'Counted in', 'Cost paid', 'Change in value', 'From, to or for', 'Reference', 'Note', 'By'], $rows];
    }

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
