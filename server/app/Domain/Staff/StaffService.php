<?php

namespace App\Domain\Staff;

use App\Domain\Licensing\Licence;
use App\Models\Church;
use App\Models\ChurchGroup;
use App\Models\ChurchUnit;
use App\Models\Department;
use App\Models\Role;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Security\Authorizer;
use App\Security\RoleCatalog;
use App\Security\Scope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use ZionEX\Platform\Audit\Actor;
use ZionEX\Platform\Audit\Recorder;

/**
 * Staff accounts and their roles. Accounts close, never delete, so the audit trail keeps their names. Nobody gives a
 * role with more than they hold there; top roles (support, super admin, owner) only from the same rank or higher. The
 * church always keeps at least one open super admin or owner.
 */
final class StaffService
{
    private const LEADERS = ['super_admin', 'owner'];

    public function __construct(private readonly Recorder $recorder, private readonly Authorizer $authz, private readonly Licence $licence) {}

    /** First run: the church's roles and its first super admin. Allowed before a licence, so they can sign in to enter it. */
    public function firstSuperAdmin(Church $church, string $name, string $email, string $password): User
    {
        if ($this->staff($church->id)->whereHas('roleAssignments', fn ($q) => $q->whereHas('role', fn ($r) => $r->where('key', '!=', 'support')))->exists()) {
            throw new StaffException('This church already has staff. Ask its super admin or owner to add you.');
        }
        self::checkPassword($password);

        return Licence::bypass(fn () => DB::transaction(function () use ($church, $name, $email, $password) {
            $actor = Actor::system($church->id, 'Installer', 'cli');
            RoleCatalog::seed($actor, $church);

            return $this->create($actor, $church->id, $name, $email, $password, null, $this->role($church->id, 'super_admin'), Scope::place($church->headOffice()));
        }));
    }

    /**
     * The SyncLytics support account (one per church), made on the server by command. It sits above the super admin,
     * every action it takes is audited, and the church's super admin or owner can switch it off. Once switched off,
     * only the church switches it on again.
     */
    public function supportAccount(Church $church, string $name, string $email, string $password): User
    {
        self::checkPassword($password);
        $actor = Actor::system($church->id, 'Support set-up', 'cli');
        Licence::bypass(fn () => DB::transaction(fn () => RoleCatalog::seed($actor, $church)));
        $role = $this->role($church->id, 'support');
        $existing = User::query()->whereHas('roleAssignments', fn ($q) => $q->where('role_id', $role->id))->first();
        if ($existing && ! $existing->is_active) {
            throw new StaffException('The church has switched the support account off. Its super admin or owner can switch it on again.');
        }

        return Licence::bypass(fn () => DB::transaction(function () use ($existing, $actor, $church, $name, $email, $password, $role) {
            if ($existing) {
                $existing->fill(['name' => trim($name), 'email' => self::email($email), 'password' => $password]);

                return $this->recorder->save($actor, $existing, 'staff.support_updated');
            }

            return $this->create($actor, $church->id, $name, $email, $password, null, $role, Scope::place($church->headOffice()));
        }));
    }

    public function add(User $by, string $name, string $email, string $password, string $roleKey, ChurchUnit|Scope $at, ?string $phone = null,
        bool $mustChangePassword = false): User
    {
        $role = $this->role($by->church_id, $roleKey);
        $scope = $this->mustGrant($by, $role, $at);
        self::checkPassword($password);
        $this->assertNewEmail($email);
        $this->assertWithinStaffLimit($by->church_id);

        return $this->recorder->transaction(fn () => $this->create($by->actor(), $by->church_id, $name, $email, $password, $phone, $role, $scope, $mustChangePassword));
    }

    public function give(User $by, User $to, string $roleKey, ChurchUnit|Scope $at): RoleAssignment
    {
        $role = $this->role($by->church_id, $roleKey);
        $scope = $this->mustGrant($by, $role, $at);
        if ($to->church_id !== $by->church_id || $this->isSupport($to)) {
            throw new StaffException("{$to->name} cannot be given roles here.");
        }
        $keys = ['user_id' => $to->id, 'role_id' => $role->id, 'unit_id' => $scope->unit->id, 'department_id' => $scope->departmentId, 'group_id' => $scope->groupId];
        if (RoleAssignment::query()->where($keys)->exists()) {
            throw new StaffException("{$to->name} already has that role there.");
        }

        return $this->recorder->save($by->actor(), new RoleAssignment($keys), 'staff.role_given');
    }

    /** Take a role away. The church keeps at least one open super admin or owner. */
    public function takeAway(User $by, RoleAssignment $a): void
    {
        $this->mustGrant($by, $a->role, $a->scope());
        $others = RoleAssignment::query()->whereKeyNot($a->id)->whereHas('role', fn ($q) => $q->where('church_id', $by->church_id)
            ->whereIn('key', self::LEADERS)->where('is_active', true))->whereHas('user', fn ($q) => $q->where('is_active', true))->exists();
        if (in_array($a->role->key, self::LEADERS, true) && ! $others) {
            throw new StaffException('This is the church\'s last super admin or owner. Make someone else super admin or owner first.');
        }
        $this->recorder->transaction(function () use ($by, $a) {
            $this->recorder->audit->record($by->actor(), 'staff.role_taken', $a, ['role' => [$a->role->key, null], 'unit_id' => [$a->unit_id, null],
                'department_id' => [$a->department_id, null], 'group_id' => [$a->group_id, null]]);
            $this->recorder->outbox->publish($by->actor(), $a, 'staff.role_taken');
            $a->delete();
        });
    }

    /**
     * Close an account: it can no longer sign in. Needs the right to give every role it holds; the support account is
     * switched off by the church's super admin or owner. Nobody closes their own account or the last leader's.
     */
    public function close(User $by, User $user, string $reason): User
    {
        $this->mustManage($by, $user);
        if ($this->leaders($by->church_id, except: $user->id) === 0 && $this->holdsAny($user, self::LEADERS)) {
            throw new StaffException('This is the church\'s last super admin or owner. Make someone else super admin or owner first.');
        }
        $user->is_active = false;

        return $this->recorder->save($by->actor(), $user, $this->isSupport($user) ? 'staff.support_switched_off' : 'staff.closed', $reason);
    }

    public function reopen(User $by, User $user): User
    {
        $this->mustManage($by, $user);
        if (! $this->isSupport($user)) {
            $this->assertWithinStaffLimit($by->church_id);
        }
        $user->is_active = true;

        return $this->recorder->save($by->actor(), $user, $this->isSupport($user) ? 'staff.support_switched_on' : 'staff.reopened');
    }

    /** "Password and a code": the second step is a code by message instead of (or as well as) the authenticator app. */
    public function setSignInMethod(User $by, User $user, string $method): User
    {
        if (! in_array($method, ['password', 'code'], true)) {
            throw new StaffException('Choose "Password" or "Password and a code".');
        }
        $this->mustManage($by, $user);
        $user->signin_method = $method;

        return $this->recorder->save($by->actor(), $user, 'staff.signin_method_changed');
    }

    /** Someone who forgot their password: a manager sets a temporary one, to be changed at the next sign-in. */
    public function setTemporaryPassword(User $by, User $user, string $password): User
    {
        $this->mustManage($by, $user);
        self::checkPassword($password);
        $user->password = $password;
        $user->must_change_password = true;

        return $this->recorder->save($by->actor(), $user, 'staff.password_reset');
    }

    /** Someone who lost their phone: a manager clears their second step; they set a new one at the next sign-in. */
    public function resetTwoStep(User $by, User $user, string $reason): User
    {
        $this->mustManage($by, $user);

        return Licence::bypass(fn () => $this->recorder->transaction(function () use ($by, $user, $reason) {
            $user->app_authentication_secret = null;
            $user->app_authentication_recovery_codes = null;
            $user->passkeys()->delete();

            return $this->recorder->save($by->actor(), $user, 'staff.two_step_reset', $reason);
        }));
    }

    /** One's own password. Allowed while the licence is read-only: it secures the account. */
    public function changeOwnPassword(User $user, string $current, string $new): User
    {
        if (! Hash::check($current, $user->password)) {
            throw new StaffException('Your current password is not right.');
        }
        if (Hash::check($new, $user->password)) {
            throw new StaffException('Choose a password different from the one you have now.');
        }
        self::checkPassword($new);
        $user->password = $new;
        $user->must_change_password = false;

        return Licence::bypass(fn () => $this->recorder->save($user->actor(), $user, 'auth.password_changed'));
    }

    /** The people told when the support account signs in: open super admins and owners. @return \Illuminate\Support\Collection<int, User> */
    public function leadersToTell(string $churchId)
    {
        return $this->staff($churchId)->where('is_active', true)
            ->whereHas('roleAssignments', fn ($q) => $q->whereHas('role', fn ($r) => $r->whereIn('key', self::LEADERS)->where('is_active', true)))->get();
    }

    public function isSupport(User $user): bool
    {
        return $this->holdsAny($user, ['support']);
    }

    /** Checks $by may give $role there and that the place fits the role; returns the scope. */
    private function mustGrant(User $by, Role $role, ChurchUnit|Scope $at): Scope
    {
        $scope = $at instanceof Scope ? $at : Scope::place($at);
        $where = $this->describe($scope);
        if (! $role->is_active) {
            throw new StaffException("The role {$role->name} is closed.");
        }
        if ($scope->kind() !== $role->scope) {
            throw new StaffException(match ($role->scope) {
                'department' => "{$role->name} is held for one department: choose the department as well as the place.",
                'group' => "{$role->name} is held for one group: choose the group.",
                default => "{$role->name} is held at a place, not for a department or group.",
            });
        }
        if ($role->isTop() && $scope->unit->level !== 'head_office') {
            throw new StaffException("{$role->name} is held for the whole church, at head office.");
        }
        if (! $scope->unit->is_active || ($scope->departmentId && ! Department::query()->whereKey($scope->departmentId)->where('is_active', true)->exists())
            || ($scope->groupId && ! ChurchGroup::query()->whereKey($scope->groupId)->where('is_active', true)->exists())) {
            throw new StaffException("{$where} is closed.");
        }
        if ($scope->unit->church_id !== $by->church_id || ! $this->authz->mayGrant($by, $role, $scope)) {
            throw new StaffException("You may not give or take the role {$role->name} at {$where}.");
        }

        return $scope;
    }

    private function mustManage(User $by, User $user): void
    {
        if ($by->is($user)) {
            throw new StaffException('You cannot close, reopen or change your own account here.');
        }
        if ($user->church_id !== $by->church_id) {
            throw new StaffException('You may not manage this account.');
        }
        if ($this->isSupport($user)) {
            if ($this->authz->rank($by) < RoleCatalog::ROLES['owner'][3]) {
                throw new StaffException('Only the church\'s super admin or owner can switch the support account off or on.');
            }

            return;
        }
        $assignments = $user->roleAssignments()->with('role', 'unit')->get();
        if ($assignments->isEmpty() && ! $this->authz->allows($by, 'staff.manage')) {
            throw new StaffException('You may not manage this account.');
        }
        foreach ($assignments as $a) {
            $this->mustGrant($by, $a->role, $a->scope());
        }
    }

    private function create(Actor $actor, string $churchId, string $name, string $email, string $password, ?string $phone, Role $role, Scope $scope,
        bool $mustChangePassword = false): User
    {
        $email = $this->assertNewEmail($email);
        $user = $this->recorder->save($actor, new User(['church_id' => $churchId, 'name' => trim($name), 'email' => $email, 'phone' => $phone,
            'password' => $password, 'must_change_password' => $mustChangePassword]), 'staff.created');
        $this->recorder->save($actor, new RoleAssignment(['user_id' => $user->id, 'role_id' => $role->id, 'unit_id' => $scope->unit->id,
            'department_id' => $scope->departmentId, 'group_id' => $scope->groupId]), 'staff.role_given');

        return $user;
    }

    private function assertNewEmail(string $email): string
    {
        $email = self::email($email);
        if (User::query()->where('email', $email)->exists()) {
            throw new StaffException("{$email} already has an account.");
        }

        return $email;
    }

    /** The licence's staff limit counts open accounts; the SyncLytics support account is not counted. */
    private function assertWithinStaffLimit(string $churchId): void
    {
        $open = $this->staff($churchId)->where('is_active', true)
            ->whereDoesntHave('roleAssignments', fn ($q) => $q->whereHas('role', fn ($r) => $r->where('key', 'support')))->count();
        $this->licence->assertWithin('users', $open, 'open staff accounts');
    }

    private function leaders(string $churchId, ?string $except = null): int
    {
        return $this->staff($churchId)->where('is_active', true)->when($except, fn ($q) => $q->whereKeyNot($except))
            ->whereHas('roleAssignments', fn ($q) => $q->whereHas('role', fn ($r) => $r->whereIn('key', self::LEADERS)->where('is_active', true)))->count();
    }

    private function holdsAny(User $user, array $keys): bool
    {
        return $user->roleAssignments()->whereHas('role', fn ($q) => $q->whereIn('key', $keys))->exists();
    }

    private function staff(string $churchId)
    {
        return User::query()->where('church_id', $churchId);
    }

    private function describe(Scope $scope): string
    {
        return $scope->groupId ? (string) ChurchGroup::query()->whereKey($scope->groupId)->value('name')
            : ($scope->departmentId ? Department::query()->whereKey($scope->departmentId)->value('name')." at {$scope->unit->name}" : $scope->unit->name);
    }

    private function role(string $churchId, string $key): Role
    {
        return Role::query()->where('church_id', $churchId)->where('key', $key)->first() ?? throw new StaffException("There is no role \"{$key}\".");
    }

    private static function email(string $email): string
    {
        $email = mb_strtolower(trim($email));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new StaffException('Enter a valid e-mail address.');
        }

        return $email;
    }

    /** At least 12 characters, not all the same kind. */
    public static function checkPassword(string $password): void
    {
        if (mb_strlen($password) < 12 || preg_match('/^(\d+|[a-z]+|[A-Z]+)$/', $password)) {
            throw new StaffException('Use a password of at least 12 characters, mixing letters with numbers or symbols.');
        }
    }
}
