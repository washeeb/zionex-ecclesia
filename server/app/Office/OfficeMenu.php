<?php

namespace App\Office;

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
                ]),
                $group('Staff', [
                    $page($any('staff.view'), 'Staff', '/staff', ['users', 'accounts', 'leaders', 'sign-in']),
                    $page($any('staff.view', 'roles.manage'), 'Roles', '/roles', ['permissions', 'titles', 'access']),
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
            $group('Structure', [
                $page($any('structure.manage'), 'Place', '/structure?new=1'),
                $page($wide('departments.manage'), 'Department', '/departments?new=1'),
                $page($any('groups.manage'), 'Group', '/departments?new=group'),
            ]),
        ], fn ($g) => $g['items'] !== []));

        return ['tabs' => $tabs, 'create' => $create];
    }
}
