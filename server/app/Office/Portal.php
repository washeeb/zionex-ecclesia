<?php

namespace App\Office;

use App\Domain\Care\Cases;
use App\Domain\Inventory\Property;
use App\Domain\Inventory\Supplies;
use App\Domain\Licensing\CheckIn;
use App\Domain\Licensing\Licence;
use App\Domain\Media\Media;
use App\Domain\Projects\Projects;
use App\Models\Attendance;
use App\Models\CareCase;
use App\Models\ChildCheckin;
use App\Models\ChurchGroup;
use App\Models\ChurchUnit;
use App\Models\Department;
use App\Models\FinanceEntry;
use App\Models\FollowUp;
use App\Models\Member;
use App\Models\MemberChange;
use App\Models\OfferingCount;
use App\Models\OnlinePayment;
use App\Models\Project;
use App\Models\ProjectTask;
use App\Models\Remittance;
use App\Models\Service;
use App\Models\User;
use App\Security\Authorizer;
use App\Security\Scope;

/**
 * What the Church Portal and the to-do list show one person: what waits for them (reminders) and the church at a
 * glance (figures), each only where they may look.
 */
final class Portal
{
    public function __construct(private readonly Authorizer $authz, private readonly Licence $licence, private readonly Cases $cases) {}

    /** @return list<array{label: string, count: int, url: string, urgent: bool}> */
    public function reminders(User $me): array
    {
        $church = $me->church;
        $out = [];
        if ($this->authz->rank($me) >= 80 && ! $church->setup_completed_at) {
            $out[] = ['label' => 'Finish setting up the church', 'count' => 1, 'url' => '/setup', 'urgent' => true];
        }
        $licence = $this->licence->status();
        if ($this->authz->allows($me, 'licence.manage') && ($licence['read_only'] || ($licence['days_left'] !== null && $licence['days_left'] <= 30))) {
            $out[] = ['label' => $licence['read_only'] ? 'Enter the licence key' : 'Renew the licence: days left', 'url' => '/licence', 'urgent' => true,
                'count' => $licence['read_only'] ? 1 : max(0, (int) $licence['days_left'])];
        }
        if ($this->authz->allows($me, 'licence.manage') && ($update = CheckIn::update())) {
            $out[] = ['label' => 'A new version of '.config('zoe.name').' is out: '.$update['version'], 'url' => '/licence', 'urgent' => false, 'count' => 1];
        }
        if ($this->authz->holdsAnywhere($me, 'staff.manage')) {
            $waiting = $this->staffWhere($me, fn ($q) => $q->where('must_change_password', true)->where('is_active', true));
            $out[] = ['label' => 'Staff still to choose their own password', 'count' => $waiting, 'url' => '/staff', 'urgent' => false];
            $noTwoStep = User::query()->where('church_id', $me->church_id)->where('is_active', true)
                ->whereNull('app_authentication_secret')->whereDoesntHave('passkeys')
                ->whereHas('roleAssignments', fn ($q) => $q->whereIn('unit_id', $this->authz->reach($me, 'staff.view'))
                    ->whereHas('role', fn ($r) => $r->where('two_step_required', true)))->count();
            $out[] = ['label' => 'Staff whose roles need a second step, not set up yet', 'count' => $noTwoStep, 'url' => '/staff', 'urgent' => $noTwoStep > 0];
        }
        $mine = FollowUp::query()->where('assigned_to', $me->id)->where('status', 'open')->whereDate('due_on', '<=', today())->count();
        if ($mine > 0 || $this->authz->holdsAnywhere($me, 'members.view')) {
            $out[] = ['label' => 'Your follow-ups due', 'count' => $mine, 'url' => '/follow-ups', 'urgent' => $mine > 0];
        }
        if ($this->authz->holdsAnywhere($me, 'members.manage')) {
            $waiting = Member::query()->where('church_id', $me->church_id)->whereIn('unit_id', $this->authz->reach($me, 'members.manage'))->where('status', 'active')
                ->whereHas('stage', fn ($s) => $s->where('key', 'first_timer'))->whereDoesntHave('followUps')->count();
            $out[] = ['label' => 'First-timers nobody is following up', 'count' => $waiting, 'url' => '/members?stage_key=first_timer&followup=none', 'urgent' => $waiting > 0];
            if (app(Licence::class)->hasExtra('member_app')) {
                $asked = MemberChange::query()->where('church_id', $me->church_id)->where('status', 'pending')
                    ->whereHas('member', fn ($m) => $m->whereIn('unit_id', $this->authz->reach($me, 'members.manage')))->count();
                $out[] = ['label' => 'Changes members asked for in the app', 'count' => $asked, 'url' => '/member-changes', 'urgent' => $asked > 0];
            }
        }
        if ($this->authz->holdsAnywhere($me, 'attendance.record')) {
            // A child left checked in after their service is a safety question, not paperwork.
            $left = ChildCheckin::query()->where('church_id', $me->church_id)->where('status', 'in')
                ->whereHas('service', fn ($s) => $s->whereIn('unit_id', $this->authz->reach($me, 'attendance.record'))->whereDate('held_on', '<', today()))->count();
            if ($left > 0) {
                $out[] = ['label' => 'Children still checked in from an earlier day', 'count' => $left, 'url' => '/children', 'urgent' => true];
            }
            $open = Service::query()->where('church_id', $me->church_id)->whereIn('unit_id', $this->authz->reach($me, 'attendance.record'))
                ->where('status', 'open')->whereDate('held_on', '<', today())->count();
            $out[] = ['label' => 'Services from earlier days still open', 'count' => $open, 'url' => '/services?status=open', 'urgent' => false];
        }
        if ($this->authz->holdsAnywhere($me, 'groups.manage')) {
            $leaderless = ChurchGroup::query()->where('church_id', $me->church_id)->where('is_active', true)->with('unit')
                ->whereDoesntHave('memberships', fn ($m) => $m->whereNull('left_on')->where('role', 'leader'))->get()
                ->filter(fn (ChurchGroup $g) => $this->authz->allows($me, 'groups.manage', Scope::group($g)))->count();
            $out[] = ['label' => 'Groups without a leader', 'count' => $leaderless, 'url' => '/groups', 'urgent' => false];
        }
        $due = CareCase::query()->where('status', 'open')->whereDate('next_contact_on', '<=', today())
            ->whereHas('carers', fn ($c) => $c->whereNull('removed_at')->where('user_id', $me->id))->count();
        if ($due > 0 || $this->authz->holdsAnywhere($me, 'care.view')) {
            $out[] = ['label' => 'Your care visits and calls due', 'count' => $due, 'url' => '/care?due=1', 'urgent' => $due > 0];
        }
        if ($this->authz->holdsAnywhere($me, 'care.manage')) {
            $nobody = CareCase::query()->where('church_id', $me->church_id)->where('status', 'open')->where('confidential', false)
                ->whereIn('unit_id', $this->authz->reach($me, 'care.manage'))->whereDoesntHave('carers', fn ($c) => $c->whereNull('removed_at'));
            $count = (clone $nobody)->count();
            $out[] = ['label' => 'Care cases nobody is caring for', 'count' => $count, 'url' => '/care?scope=all&unassigned=1',
                'urgent' => (clone $nobody)->where('urgent', true)->exists()];
        }
        if (Authorizer::licensed('projects.view')) {
            $tasks = ProjectTask::query()->where('assignee_id', $me->id)->whereIn('status', ['todo', 'doing'])->whereDate('due_on', '<=', today())
                ->whereHas('project', fn ($p) => $p->whereIn('status', Project::OPEN))->count();
            if ($tasks > 0 || $this->authz->holdsAnywhere($me, 'projects.view')) {
                $out[] = ['label' => 'Your tasks due', 'count' => $tasks, 'url' => '/my-tasks', 'urgent' => $tasks > 0];
            }
            if ($this->authz->holdsAnywhere($me, 'projects.manage')) {
                $projects = app(Projects::class);
                $late = $projects->visible($me)->whereIn('status', Project::OPEN)->whereDate('due_on', '<', today())->with('unit')->get()
                    ->filter(fn (Project $p) => $projects->mayManage($me, $p))->count();
                $out[] = ['label' => 'Projects past the day they were due', 'count' => $late, 'url' => '/projects?late=1', 'urgent' => false];
            }
        }
        if (Authorizer::licensed('inventory.manage') && $this->authz->holdsAnywhere($me, 'inventory.manage')) {
            $late = app(Property::class)->lateLoans($me);
            $out[] = ['label' => 'Property lent out past the day it was due back', 'count' => $late, 'url' => '/property-loans?status=late', 'urgent' => false];
            $out[] = ['label' => 'Supplies running low', 'count' => app(Supplies::class)->low($me)->count(), 'url' => '/supplies?low=1', 'urgent' => false];
        }
        if (Authorizer::licensed('media.manage') && $this->authz->holdsAnywhere($me, 'media.manage')) {
            // A live service past its start by more than an hour, never started: start it or call it off.
            $stale = app(Media::class)->streams($me)->where('status', 'scheduled')->where('starts_at', '<', now()->subHour())->count();
            $out[] = ['label' => 'Live services past their start, never started', 'count' => $stale, 'url' => '/live', 'urgent' => false];
        }
        if ($this->authz->holdsAnywhere($me, 'giving.record')) {
            // A count waits for someone other than whoever last changed it.
            $counts = OfferingCount::query()->where('church_id', $me->church_id)->where('status', 'open')->where('counted_by', '!=', $me->id)
                ->whereIn('unit_id', $this->authz->reach($me, 'giving.record'))->count();
            $out[] = ['label' => 'Offering counts waiting for a second person', 'count' => $counts, 'url' => '/offering-counts', 'urgent' => $counts > 0];
        }
        if ($this->authz->holdsAnywhere($me, 'giving.record')) {
            $odd = OnlinePayment::query()->where('church_id', $me->church_id)->where('status', 'mismatch')
                ->whereIn('unit_id', $this->authz->reach($me, 'giving.record'))->count();
            if ($odd > 0) {
                $out[] = ['label' => 'Online payments with an unexpected amount', 'count' => $odd, 'url' => '/online-payments?status=mismatch', 'urgent' => true];
            }
        }
        if ($this->authz->holdsAnywhere($me, 'finance.approve')) {
            $waiting = FinanceEntry::query()->where('church_id', $me->church_id)->where('status', 'waiting')->where('entered_by', '!=', $me->id)
                ->whereIn('unit_id', $this->authz->reach($me, 'finance.approve'))->count();
            $out[] = ['label' => 'Payments waiting for your approval', 'count' => $waiting, 'url' => '/cash-book?status=waiting', 'urgent' => $waiting > 0];
        }
        if ($this->authz->holdsAnywhere($me, 'finance.manage')) {
            $toReceive = Remittance::query()->where('church_id', $me->church_id)->where('status', 'sent')
                ->whereIn('to_unit_id', $this->authz->reach($me, 'finance.manage'))->count();
            $out[] = ['label' => 'Remittances to confirm as received', 'count' => $toReceive, 'url' => '/remittances?status=sent', 'urgent' => false];
        }
        $unread = $me->unreadNotifications()->count();
        $out[] = ['label' => 'Unread notifications', 'count' => $unread, 'url' => '/', 'urgent' => false];

        return $out;
    }

    /** @return list<array{label: string, value: int, url: string|null}> */
    public function figures(User $me): array
    {
        $church = $me->church_id;
        $out = [];
        if ($this->authz->holdsAnywhere($me, 'structure.view')) {
            $units = ChurchUnit::query()->where('church_id', $church)->where('is_active', true)->selectRaw('level, count(*) as n')->groupBy('level')->pluck('n', 'level');
            foreach (['area' => 'Areas', 'district' => 'Districts', 'assembly' => 'Assemblies'] as $level => $label) {
                if ($level === 'area' && ! $me->church->uses_areas || $level === 'district' && ! $me->church->uses_districts) {
                    continue;
                }
                $out[] = ['label' => $label, 'value' => (int) ($units[$level] ?? 0), 'url' => '/structure'];
            }
        }
        if ($this->authz->holdsAnywhere($me, 'departments.view')) {
            $out[] = ['label' => 'Departments', 'value' => Department::query()->where('church_id', $church)->where('is_active', true)->count(), 'url' => '/departments'];
        }
        if ($this->authz->holdsAnywhere($me, 'groups.view')) {
            $out[] = ['label' => 'Groups', 'value' => ChurchGroup::query()->where('church_id', $church)->where('is_active', true)->count(), 'url' => '/departments'];
        }
        if ($this->authz->holdsAnywhere($me, 'members.view')) {
            $seen = Member::query()->where('church_id', $church)->whereIn('unit_id', $this->authz->reach($me, 'members.view'))->where('status', 'active');
            $out[] = ['label' => 'Members and visitors', 'value' => (clone $seen)->count(), 'url' => '/members'];
            $out[] = ['label' => 'First-timers this month', 'value' => (clone $seen)->where('first_visit_on', '>=', today()->startOfMonth())->count(), 'url' => '/members?since='.today()->startOfMonth()->toDateString()];
        }
        if ($this->authz->holdsAnywhere($me, 'attendance.view')) {
            $since = today()->subDays(6)->toDateString();
            $services = Service::query()->where('church_id', $church)->whereIn('unit_id', $this->authz->reach($me, 'attendance.view'))->whereDate('held_on', '>=', $since);
            $out[] = ['label' => 'Checked in, last 7 days', 'url' => '/services?from='.$since,
                'value' => Attendance::query()->whereNull('removed_at')->whereIn('service_id', (clone $services)->select('id'))->count()];
        }
        if ($this->authz->holdsAnywhere($me, 'care.view') || $this->authz->holdsAnywhere($me, 'care.manage')) {
            $out[] = ['label' => 'Open care cases', 'url' => '/care?scope=all', 'value' => $this->cases->visible($me)->where('status', 'open')->count()];
        }
        if ($this->authz->holdsAnywhere($me, 'staff.view')) {
            $out[] = ['label' => 'Staff', 'value' => $this->staffWhere($me, fn ($q) => $q->where('is_active', true)), 'url' => '/staff'];
        }

        return $out;
    }

    /** Staff the person may see (where they hold staff.view), matching the filter; the support account is not counted. */
    private function staffWhere(User $me, callable $filter): int
    {
        $units = $this->authz->reach($me, 'staff.view');
        $q = User::query()->where('church_id', $me->church_id)
            ->whereDoesntHave('roleAssignments', fn ($a) => $a->whereHas('role', fn ($r) => $r->where('key', 'support')))
            ->whereHas('roleAssignments', fn ($a) => $a->whereIn('unit_id', $units));
        $filter($q);

        return $q->count();
    }
}
