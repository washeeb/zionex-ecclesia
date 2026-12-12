<?php

namespace App\Security;

use App\Domain\Licensing\Licence;
use App\Models\Church;
use App\Models\Role;
use ZionEX\Platform\Audit\Actor;
use ZionEX\Platform\Audit\Recorder;

/**
 * The permissions Zoe knows and the roles every church starts with (owner decision 2026-12-08). Deny by default:
 * a person can do only what one of their roles names, where the role is held.
 *
 * Every permission names the part of the plan that builds its screens; the back office shows only those built so
 * far. Permissions for paid extras do nothing until the licence opens that extra.
 *
 * Top roles, highest first: SyncLytics support (made by command, never given in the app; the church can switch it
 * off), super admin (the church's top leader), owner. A top role is given only by someone of the same rank or higher.
 * IT administrators look after staff accounts, the licence and the backups (encrypted, so they read no church data).
 */
final class RoleCatalog
{
    /** key => [label, part of the plan that builds it (1, '2a', '2b', 3…)] */
    public const PERMISSIONS = [
        'church.manage' => ['Change the church\'s details and logo', 1],
        'structure.view' => ['See the church structure', 1],
        'structure.manage' => ['Add, rename and close areas, districts and assemblies', 1],
        'departments.view' => ['See departments', 1],
        'departments.manage' => ['Add, rename and close departments', 1],
        'groups.view' => ['See groups', 1],
        'groups.manage' => ['Add, rename and close groups, and keep who is in them', 1],
        'staff.view' => ['See staff and their roles', 1],
        'staff.manage' => ['Add staff, give and take away roles, close accounts', 1],
        'roles.manage' => ['Make and change the church\'s own roles', 1],
        'licence.manage' => ['See and enter the licence', 1],
        'audit.view' => ['See the audit trail', 1],
        'backups.manage' => ['Make, check and download backups (encrypted; restoring is done on the server)', '12b'],
        'members.view' => ['See members and visitors', '2a'],
        'members.manage' => ['Add and change members, visitors and follow-ups', '2a'],
        'members.erase' => ['Erase a person\'s details on their request (cannot be undone)', '2a'],
        'attendance.view' => ['See attendance', '2b'],
        'attendance.record' => ['Record attendance and check people in', '2b'],
        'reports.view' => ['See reports', '2b'],
        'care.view' => ['See pastoral care and prayer requests given to them', 3],
        'care.manage' => ['Take, assign and follow up pastoral care and prayer requests', 3],
        'events.view' => ['See events and rotas', 5],
        'events.manage' => ['Plan events, services and rotas', 5],
        'events.checkin' => ['Check people in at events', 5],
        'messages.send' => ['Send messages to members', 6],
        'announcements.manage' => ['Put up notices (announcements)', '6b'],
        'giving.view' => ['See giving', '7a'],
        'giving.record' => ['Record giving and count offerings', '7a'],
        'finance.view' => ['See church accounts', '7b'],
        'finance.manage' => ['Enter income and expenses, budgets and bank', '7b'],
        'finance.approve' => ['Approve payments and remittances', '7b'],
        'projects.view' => ['See projects and tasks', 8],
        'projects.manage' => ['Run projects and tasks', 8],
        'inventory.view' => ['See church property and supplies', 9],
        'inventory.manage' => ['Look after church property and supplies', 9],
        'media.manage' => ['Run live streams, sermons and the podcast', '10a'],
    ];

    /** Permissions that belong to a paid extra (config zoe.paid_extras): nobody holds them unless the licence names it. */
    private const EXTRA_OF = ['giving.' => 'giving', 'finance.' => 'giving', 'projects.' => 'projects', 'inventory.' => 'inventory', 'media.' => 'media'];

    /** The paid extra a permission belongs to, or null for the base licence. */
    public static function extraOf(string $permission): ?string
    {
        foreach (self::EXTRA_OF as $prefix => $extra) {
            if (str_starts_with($permission, $prefix)) {
                return $extra;
            }
        }

        return null;
    }

    /** A role holding any of these asks for a second step at sign-in: staff, licence, money, pastoral care, the audit trail. */
    private const SENSITIVE = ['*', 'members.erase', 'staff.manage', 'roles.manage', 'licence.manage', 'backups.manage', 'audit.view', 'care.view', 'care.manage',
        'giving.view', 'giving.record', 'finance.view', 'finance.manage', 'finance.approve'];

    private const SEE_MOST = ['structure.view', 'departments.view', 'groups.view', 'staff.view', 'members.view', 'attendance.view',
        'reports.view', 'events.view'];

    /** key => [name, permissions ('*' = all), scope (place | department | group), rank] */
    public const ROLES = [
        'support' => ['SyncLytics support', ['*'], 'place', 100],
        'super_admin' => ['Super admin', ['*'], 'place', 90],
        'owner' => ['Owner', ['*'], 'place', 80],
        'administrator' => ['Church administrator', [...self::SEE_MOST, 'structure.manage', 'departments.manage', 'groups.manage', 'staff.manage',
            'roles.manage', 'audit.view', 'church.manage', 'members.manage', 'attendance.record', 'events.manage', 'events.checkin',
            'messages.send', 'announcements.manage', 'projects.view', 'projects.manage', 'inventory.view', 'inventory.manage', 'media.manage'], 'place', 0],
        'it_admin' => ['IT administrator', ['staff.view', 'staff.manage', 'licence.manage', 'backups.manage'], 'place', 0],
        'area_head' => ['Area head', [...self::SEE_MOST, 'care.view', 'giving.view', 'messages.send', 'announcements.manage'], 'place', 0],
        'district_pastor' => ['District pastor', [...self::SEE_MOST, 'groups.manage', 'staff.manage', 'members.manage', 'attendance.record', 'care.view', 'care.manage',
            'giving.view', 'events.manage', 'events.checkin', 'messages.send', 'announcements.manage', 'projects.view', 'projects.manage', 'inventory.view', 'inventory.manage',
            'media.manage'], 'place', 0],
        'pastor' => ['Pastor', [...self::SEE_MOST, 'groups.manage', 'members.manage', 'attendance.record', 'care.view', 'care.manage',
            'events.manage', 'events.checkin', 'messages.send', 'announcements.manage', 'projects.view', 'projects.manage', 'inventory.view', 'inventory.manage',
            'media.manage'], 'place', 0],
        'presiding_elder' => ['Presiding elder', [...self::SEE_MOST, 'groups.manage', 'members.manage', 'attendance.record', 'events.manage', 'events.checkin',
            'messages.send', 'announcements.manage', 'projects.view', 'inventory.view'], 'place', 0],
        'elder' => ['Elder', ['structure.view', 'groups.view', 'members.view', 'attendance.view', 'attendance.record', 'events.view'], 'place', 0],
        'deacon' => ['Deacon or deaconess', ['members.view', 'attendance.record', 'events.view', 'events.checkin'], 'place', 0],
        'secretary' => ['Secretary', ['structure.view', 'departments.view', 'groups.view', 'members.view', 'members.manage', 'attendance.view',
            'attendance.record', 'reports.view', 'events.view', 'events.manage', 'announcements.manage', 'projects.view', 'inventory.view'], 'place', 0],
        'department_head' => ['Department head', ['departments.view', 'groups.view', 'groups.manage', 'staff.view', 'staff.manage', 'members.view',
            'attendance.view', 'attendance.record', 'reports.view', 'events.view', 'events.manage', 'messages.send', 'announcements.manage', 'projects.view',
            'projects.manage', 'inventory.view', 'inventory.manage'], 'department', 0],
        'group_leader' => ['Group leader', ['groups.view', 'members.view', 'attendance.view', 'attendance.record', 'events.view', 'messages.send'], 'group', 0],
        'finance_officer' => ['Finance officer', ['giving.view', 'giving.record', 'finance.view', 'finance.manage', 'reports.view'], 'place', 0],
        'finance_approver' => ['Finance approver', ['giving.view', 'finance.view', 'finance.approve', 'reports.view'], 'place', 0],
        'auditor' => ['Auditor', [...self::SEE_MOST, 'audit.view', 'giving.view', 'finance.view', 'projects.view', 'inventory.view'], 'place', 0],
        'data_clerk' => ['Data entry clerk', ['members.view', 'members.manage', 'attendance.view', 'attendance.record'], 'place', 0],
        'care_officer' => ['Welfare and care officer', ['members.view', 'care.view', 'care.manage'], 'place', 0],
        'media_team' => ['Media team', ['events.view', 'media.manage'], 'place', 0],
        'events_coordinator' => ['Events coordinator', ['members.view', 'events.view', 'events.manage', 'events.checkin'], 'place', 0],
        'projects_coordinator' => ['Projects coordinator', ['structure.view', 'departments.view', 'staff.view', 'projects.view', 'projects.manage'], 'place', 0],
        'property_officer' => ['Property and stores officer', ['structure.view', 'departments.view', 'staff.view', 'members.view', 'inventory.view', 'inventory.manage'], 'place', 0],
        'communications_officer' => ['Communications officer', ['members.view', 'messages.send', 'announcements.manage'], 'place', 0],
    ];

    public const SCOPES = ['place' => 'A place', 'department' => 'One department at a place', 'group' => 'One group'];

    /** Permissions whose screens exist (config zoe.built_part), for the role editor. @return array<string, array{0: string, 1: int|string}> */
    public static function built(): array
    {
        $licence = app(Licence::class);

        return array_filter(self::PERMISSIONS, fn (array $p, string $key) => strnatcmp((string) $p[1], (string) config('zoe.built_part', '1')) <= 0
            && (($extra = self::extraOf($key)) === null || $licence->hasExtra($extra)), ARRAY_FILTER_USE_BOTH);
    }

    public static function needsTwoStep(array $permissions): bool
    {
        return array_intersect($permissions, self::SENSITIVE) !== [];
    }

    /** Add any missing system roles to the church (never changes one that exists: the church may have renamed it). */
    /**
     * Give the church's own copies of the system roles the permissions a later part added to them in this catalogue.
     * Seeding only adds missing roles, so without this a church set up before a part never gets its new permissions.
     * Only the permissions named, and only on roles still marked as system roles.
     *
     * @param  list<string>  $permissions
     */
    public static function grantNew(Actor $actor, Church $church, array $permissions): int
    {
        $n = 0;
        foreach (Role::query()->where('church_id', $church->id)->where('is_system', true)->get() as $role) {
            $catalogue = self::ROLES[$role->key][1] ?? [];
            if (in_array('*', $role->permissions, true)) {
                continue;
            }
            $add = array_values(array_diff(array_intersect($permissions, $catalogue), $role->permissions));
            if ($add !== []) {
                $role->permissions = [...$role->permissions, ...$add];
                $role->two_step_required = $role->two_step_required || self::needsTwoStep($role->permissions);
                app(Recorder::class)->save($actor, $role, 'role.permissions_added');
                $n++;
            }
        }

        return $n;
    }

    public static function seed(Actor $actor, Church $church): void
    {
        foreach (self::ROLES as $key => [$name, $permissions, $scope, $rank]) {
            if (! Role::query()->where('church_id', $church->id)->where('key', $key)->exists()) {
                app(Recorder::class)->save($actor, new Role(['church_id' => $church->id, 'key' => $key, 'name' => $name, 'permissions' => $permissions,
                    'scope' => $scope, 'rank' => $rank, 'two_step_required' => self::needsTwoStep($permissions), 'is_system' => true]), 'role.created');
            }
        }
    }
}
