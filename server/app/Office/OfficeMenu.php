<?php

namespace App\Office;

use App\Domain\Licensing\Licence;
use App\Models\Asset;
use App\Models\PrayerChain;
use App\Models\Project;
use App\Models\ProjectTask;
use App\Models\User;
use App\Security\Authorizer;

/**
 * The back office's menu for one person, in the ZionEX shape (areas → sections → groups → pages, and Create): only
 * the pages they may open. The screens show nothing the server would refuse; the server still checks every request.
 */
final class OfficeMenu
{
    public function __construct(private readonly Authorizer $authz) {}

    /** @return array{tabs: list<array<string, mixed>>, create: list<array<string, mixed>>} */
    public function for(User $me): array
    {
        $any = fn (string ...$p) => collect($p)->contains(fn ($x) => $this->authz->holdsAnywhere($me, $x));
        $wide = fn (string $p) => $this->authz->allows($me, $p);
        $top = $this->authz->rank($me) >= 80;
        // Being on a prayer chain is what lets someone read its requests, whatever their roles.
        $onChain = PrayerChain::query()->where('is_active', true)->whereHas('users', fn ($u) => $u->where('users.id', $me->id))->exists();

        // Leading a project or being given a task is what lets someone see it, whatever their roles (paid extra `projects`).
        $projectsOn = Authorizer::licensed('projects.view');
        $myTasks = $projectsOn && (ProjectTask::query()->where('assignee_id', $me->id)->exists() || Project::query()->where('lead_id', $me->id)->exists());
        // Keeping an item of church property lets someone see it (paid extra `inventory`).
        $keeps = Authorizer::licensed('inventory.view') && Asset::query()->where('keeper_id', $me->id)->where('status', '!=', 'disposed')->exists();

        // Members asking to change their details in the member app (paid extra `member_app`).
        $memberApp = app(Licence::class)->hasExtra('member_app');

        $page = fn (bool $show, string $label, string $url, array $words = []) => $show ? ['label' => $label, 'url' => $url, 'words' => $words] : null;
        $group = fn (string $label, array $items) => ['label' => $label, 'items' => array_values(array_filter($items))];
        $tab = function (string $label, string $icon, array $groups) {
            $groups = array_values(array_filter($groups, fn ($g) => $g['items'] !== []));

            return $groups === [] ? null : ['label' => $label, 'icon' => $icon, 'sections' => [['label' => $label, 'groups' => $groups]]];
        };

        $tabs = array_values(array_filter([
            $tab('Structure', 'structure', [
                $group('', [
                    $page($any('structure.view', 'groups.view'), 'Places', '/structure', ['areas', 'districts', 'assemblies', 'branches', 'head office']),
                    $page($any('departments.view', 'groups.view'), 'Departments & groups', '/departments', ['ministries', 'cells', 'fellowships']),
                ]),
            ]),
            $tab('People', 'staff', [
                $group('Members', [
                    $page($any('members.view'), 'Members', '/members', ['people', 'visitors', 'first-timers', 'families', 'congregation']),
                    $page($any('members.view'), 'Follow-ups', '/follow-ups', ['visitors', 'calls', 'visits', 'first-timers']),
                    $page($any('members.view'), 'Member journey', '/journey', ['stages', 'baptised', 'workers', 'milestones']),
                    $page($memberApp && $any('members.manage'), 'Changes from the app', '/member-changes', ['member app', 'approve', 'details', 'requests']),
                ]),
                $group('Groups and ministries', [
                    $page($any('groups.view') && $any('members.view'), 'Groups', '/groups', ['cells', 'home groups', 'fellowships', 'choir', 'register']),
                    $page($any('departments.view', 'groups.view') && $any('members.view'), 'Ministries', '/ministries', ['departments', 'workers', 'serving', 'youth', 'women']),
                    $page($any('departments.view', 'groups.view') && $any('members.view'), 'Leaders', '/leaders', ['heads', 'leaders list', 'contacts']),
                ]),
                $group('Staff', [
                    $page($any('staff.view'), 'Staff', '/staff', ['users', 'accounts', 'leaders', 'sign-in']),
                    $page($any('staff.view', 'roles.manage'), 'Roles', '/roles', ['permissions', 'titles', 'access']),
                ]),
            ]),
            $tab('Services', 'events', [
                $group('Check-in', [
                    $page($any('attendance.record'), 'Check-in', '/check-in', ['attendance', 'register', 'QR', 'scan', 'member card', 'today']),
                    $page($any('attendance.record'), 'Children\'s check-in', '/children', ['kids', 'pick-up', 'labels', 'nursery', 'Sunday school', 'collect']),
                ]),
                $group('Events', [
                    $page($any('events.view', 'events.manage', 'events.checkin'), 'Events', '/events', ['calendar', 'conference', 'programme', 'tickets', 'RSVP', 'sign-up', 'registration']),
                ]),
                $group('Planning', [
                    $page($any('events.view', 'events.manage', 'events.checkin'), 'Service plans', '/service-plans', ['order of service', 'programme', 'liturgy', 'preacher', 'sermon', 'worship']),
                    $page($any('events.view', 'events.manage', 'events.checkin'), 'Rotas', '/rotas', ['roster', 'ushers', 'duty', 'serving', 'choir', 'sound', 'schedule']),
                    $page($any('events.view', 'events.manage', 'events.checkin'), 'Songs', '/songs', ['hymns', 'worship', 'praise', 'lyrics', 'choruses']),
                ]),
                $group('Attendance', [
                    $page($any('attendance.view', 'attendance.record'), 'Services', '/services', ['attendance', 'headcount', 'register', 'Sunday']),
                    $page($any('reports.view'), 'Attendance report', '/attendance-report', ['absent', 'not seen', 'trend', 'figures']),
                    $page($any('attendance.record'), 'Service times & rooms', '/attendance-setup', ['schedule', 'children\'s rooms', 'classes', 'weekly']),
                ]),
            ]),
            $tab('Messages', 'messages', [
                $group('Messages', [
                    $page($any('messages.send'), 'Messages', '/messages', ['SMS', 'text', 'e-mail', 'bulk', 'send', 'broadcast']),
                    $page($any('messages.send'), 'Saved wordings', '/message-templates', ['templates', 'drafts', 'SMS']),
                    $page($any('messages.send'), 'Stop list', '/message-stops', ['opt-out', 'unsubscribe', 'do not contact', 'STOP']),
                ]),
                $group('Notices', [
                    $page($any('announcements.manage', 'members.view', 'events.view', 'messages.send'), 'Notices', '/announcements', ['announcements', 'bulletin', 'notice board', 'news']),
                ]),
                $group('Set-up', [
                    $page($wide('church.manage'), 'Message settings & reminders', '/message-settings', ['SMS provider', 'Hubtel', 'Arkesel', 'mNotify', 'Twilio', 'sender ID', 'credit', 'reminders', 'birthdays']),
                ]),
            ]),
            $tab('Giving', 'giving', [
                $group('Giving', [
                    $page($any('giving.view', 'giving.record'), 'Gifts', '/giving', ['tithes', 'offerings', 'seeds', 'donations', 'MoMo', 'receipts', 'contributions']),
                    $page($any('giving.view', 'giving.record'), 'Offering counts', '/offering-counts', ['count', 'cash', 'collection', 'denominations', 'notes', 'coins']),
                    $page($any('giving.view'), 'Pledges', '/pledges', ['promises', 'commitments', 'building fund', 'project']),
                    $page($any('giving.view'), 'Receipts and statements', '/receipts', ['send receipts', 'SMS receipt', 'e-mail receipt', 'yearly statement', 'tax']),
                    $page($any('giving.view'), 'Online payments', '/online-payments', ['online giving', 'Paystack', 'Hubtel', 'Flutterwave', 'card', 'MoMo', 'web']),
                ]),
                $group('Accounts', [
                    $page($any('finance.view', 'finance.manage'), 'Cash book', '/cash-book', ['income', 'expenses', 'payments', 'bank', 'transfers', 'petty cash']),
                    $page($any('finance.approve'), 'Approvals', '/cash-book?status=waiting', ['approve', 'payments', 'expenses', 'waiting']),
                    $page($any('finance.view', 'finance.manage'), 'Remittances', '/remittances', ['head office', 'district', 'tithe of tithes', 'dues', 'returns']),
                    $page($any('finance.view', 'finance.manage'), 'Budgets', '/budgets', ['budget', 'plan', 'year', 'actual']),
                ]),
                $group('Reports', [
                    $page($any('giving.view'), 'Giving totals', '/giving-totals', ['report', 'by fund', 'monthly', 'summary']),
                    $page($any('finance.view'), 'Income and expenditure', '/income-expenditure', ['statement', 'surplus', 'deficit', 'accounts', 'report']),
                ]),
                $group('Set-up', [
                    $page($wide('finance.manage'), 'Online payment settings', '/payment-settings', ['Paystack', 'Hubtel', 'Flutterwave', 'gateway', 'giving page', 'keys']),
                    $page($wide('giving.record'), 'Funds', '/giving-funds', ['tithe', 'offering', 'seed', 'project', 'accounts']),
                    $page($any('finance.view', 'finance.manage'), 'Money accounts and rules', '/money-accounts', ['bank', 'cash box', 'MoMo wallet', 'categories', 'approval limit', 'remittance share']),
                ]),
            ]),
            $tab('Projects', 'todo', [
                $group('Projects', [
                    $page($any('projects.view', 'projects.manage') || $myTasks, 'Projects', '/projects', ['building', 'programme', 'outreach', 'tasks', 'progress', 'committee']),
                    $page($any('projects.view', 'projects.manage') || $myTasks, 'My tasks', '/my-tasks', ['to do', 'assigned', 'due', 'work']),
                ]),
            ]),
            $tab('Property', 'stock', [
                $group('Property', [
                    $page($any('inventory.view', 'inventory.manage') || $keeps, 'Property register', '/property', ['assets', 'equipment', 'instruments', 'chairs', 'vehicles', 'inventory', 'custodian']),
                    $page($any('inventory.view', 'inventory.manage'), 'Lent out', '/property-loans', ['loans', 'borrowed', 'returned', 'overdue']),
                ]),
                $group('Supplies', [
                    $page($any('inventory.view', 'inventory.manage'), 'Supplies', '/supplies', ['stock', 'stores', 'communion', 'envelopes', 'cleaning', 'running low', 'count']),
                ]),
            ]),
            $tab('Media', 'media', [
                $group('Live and sermons', [
                    $page($any('media.manage'), 'Live services', '/live', ['stream', 'youtube', 'broadcast', 'online service', 'watch']),
                    $page($any('media.manage'), 'Sermons', '/sermons', ['messages', 'preaching', 'series', 'archive', 'recordings', 'notes']),
                    $page($wide('media.manage'), 'Podcast', '/podcast', ['audio', 'episodes', 'apple podcasts', 'spotify', 'rss', 'feed']),
                ]),
            ]),
            $tab('Care', 'care', [
                $group('Pastoral care', [
                    $page($any('care.view', 'care.manage'), 'Care cases', '/care', ['pastoral', 'visits', 'welfare', 'hospital', 'bereavement', 'counselling']),
                ]),
                $group('Prayer', [
                    $page($any('care.view', 'care.manage', 'members.manage', 'members.view') || $onChain, 'Prayer requests', '/prayer', ['intercession', 'testimonies', 'answered']),
                    $page($any('care.manage'), 'Prayer chains', '/prayer-chains', ['intercessors', 'prayer team', 'prayer warriors']),
                ]),
            ]),
            $tab('Church', 'church', [
                $group('The church', [
                    $page($wide('church.manage'), 'Church details', '/church', ['name', 'logo', 'address', 'contact']),
                    $page($top, 'Set-up', '/setup', ['wizard', 'first run', 'start']),
                ]),
                $group('Oversight', [
                    $page($wide('audit.view'), 'Audit trail', '/audit', ['history', 'log', 'changes']),
                    $page($wide('licence.manage'), 'Licence', '/licence', ['key', 'activate', 'subscription']),
                    $page($wide('backups.manage'), 'Backups', '/backups', ['backup', 'restore', 'copy', 'safety']),
                ]),
            ]),
        ]));

        $create = array_values(array_filter([
            $group('People', [
                $page($any('members.manage'), 'Member', '/members?new=member'),
                $page($any('members.manage'), 'First-timer', '/members?new=visitor'),
                $page($any('staff.manage'), 'Staff member', '/staff?new=1'),
                $page($wide('roles.manage'), 'Church role', '/roles?new=1'),
            ]),
            $group('Services', [
                $page($any('attendance.record'), 'Service', '/services?new=1'),
                $page($any('events.manage'), 'Event', '/events?new=1'),
                $page($any('events.manage'), 'Service plan', '/service-plans?new=1'),
            ]),
            $group('Messages', [
                $page($any('messages.send'), 'SMS', '/messages/new?channel=sms'),
                $page($any('messages.send'), 'E-mail', '/messages/new?channel=email'),
                $page($any('announcements.manage'), 'Notice', '/announcements?new=1'),
            ]),
            $group('Giving', [
                $page($any('giving.record'), 'Gift', '/giving?new=1'),
                $page($any('giving.record'), 'Offering count', '/offering-counts?new=1'),
                $page($any('giving.record'), 'Pledge', '/pledges?new=1'),
                $page($any('finance.manage'), 'Income or expense', '/cash-book?new=1'),
                $page($any('finance.manage'), 'Remittance', '/remittances?new=1'),
            ]),
            $group('Projects', [
                $page($any('projects.manage'), 'Project', '/projects?new=1'),
            ]),
            $group('Property', [
                $page($any('inventory.manage'), 'Item of property', '/property?new=1'),
                $page($any('inventory.manage'), 'Supply', '/supplies?new=1'),
            ]),
            $group('Media', [
                $page($any('media.manage'), 'Live service', '/live?new=1'),
                $page($any('media.manage'), 'Sermon', '/sermons?new=1'),
                $page($wide('media.manage'), 'Podcast episode', '/podcast?new=1'),
            ]),
            $group('Care', [
                $page($any('care.view', 'care.manage'), 'Care case', '/care?new=1'),
                $page($any('care.view', 'care.manage', 'members.manage'), 'Prayer request', '/prayer?new=1'),
            ]),
            $group('Structure', [
                $page($any('structure.manage'), 'Place', '/structure?new=1'),
                $page($wide('departments.manage'), 'Department', '/departments?new=1'),
                $page($any('groups.manage'), 'Group', '/departments?new=group'),
            ]),
        ], fn ($g) => $g['items'] !== []));

        return ['tabs' => $tabs, 'create' => $create];
    }
}
