<?php

namespace App\Domain\Staff;

use App\Domain\Licensing\Licence;
use App\Models\Church;
use App\Models\ChurchUnit;
use App\Models\Role;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Security\Authorizer;
use App\Security\RoleCatalog;
use Illuminate\Support\Facades\DB;
use ZionEX\Platform\Audit\Actor;
use ZionEX\Platform\Audit\Recorder;

/**
 * Staff accounts and their roles. Accounts close, never delete, so the audit trail keeps its names. Nobody can give a
 * role with more than they have themselves at that place, and only an owner makes another owner.
 */
final class StaffService
{
    public function __construct(private readonly Recorder $recorder, private readonly Authorizer $authz, private readonly Licence $licence) {}

    /** First run: the church's roles and its owner. Allowed before a licence, so the owner can sign in to enter it. */
    public function firstOwner(Church $church, string $name, string $email, string $password): User
    {
        if (User::query()->where('church_id', $church->id)->exists()) {
            throw new StaffException('This church already has staff. Ask its owner to add you.');
        }
        self::checkPassword($password);

        return Licence::bypass(fn () => DB::transaction(function () use ($church, $name, $email, $password) {
            $actor = Actor::system($church->id, 'Installer', 'cli');
            RoleCatalog::seed($actor, $church);
            $owner = $this->recorder->save($actor, new User(['church_id' => $church->id, 'name' => trim($name), 'email' => self::email($email), 'password' => $password]), 'staff.created');
            $this->recorder->save($actor, new RoleAssignment(['user_id' => $owner->id, 'role_id' => $this->role($church->id, 'owner')->id,
                'unit_id' => $church->headOffice()->id]), 'staff.role_given');

            return $owner;
        }));
    }

    public function add(User $by, string $name, string $email, string $password, string $roleKey, ChurchUnit $at, ?string $phone = null): User
    {
        $role = $this->role($by->church_id, $roleKey);
        $this->mustGrant($by, $role, $at);
        $email = self::email($email);
        if (User::query()->where('email', $email)->exists()) {
            throw new StaffException("{$email} already has an account.");
        }
        self::checkPassword($password);
        $this->licence->assertWithin('users', User::query()->where('church_id', $by->church_id)->where('is_active', true)->count(), 'active staff accounts');

        return $this->recorder->transaction(function () use ($by, $name, $email, $password, $role, $at, $phone) {
            $user = $this->recorder->save($by->actor(), new User(['church_id' => $by->church_id, 'name' => trim($name), 'email' => $email, 'phone' => $phone,
                'password' => $password]), 'staff.created');
            $this->recorder->save($by->actor(), new RoleAssignment(['user_id' => $user->id, 'role_id' => $role->id, 'unit_id' => $at->id]), 'staff.role_given');

            return $user;
        });
    }

    public function give(User $by, User $to, string $roleKey, ChurchUnit $at): RoleAssignment
    {
        $role = $this->role($by->church_id, $roleKey);
        $this->mustGrant($by, $role, $at);
        if (RoleAssignment::query()->where(['user_id' => $to->id, 'role_id' => $role->id, 'unit_id' => $at->id])->exists()) {
            throw new StaffException("{$to->name} is already {$role->name} at {$at->name}.");
        }

        return $this->recorder->save($by->actor(), new RoleAssignment(['user_id' => $to->id, 'role_id' => $role->id, 'unit_id' => $at->id]), 'staff.role_given');
    }

    /** Take a role away. The last owner keeps theirs, so the church is never left without one. */
    public function takeAway(User $by, RoleAssignment $a): void
    {
        $this->mustGrant($by, $a->role, $a->unit);
        if ($a->role->key === 'owner' && RoleAssignment::query()->where('role_id', $a->role_id)->count() === 1) {
            throw new StaffException('This is the last owner. Make someone else owner first.');
        }
        $this->recorder->transaction(function () use ($by, $a) {
            $this->recorder->audit->record($by->actor(), 'staff.role_taken', $a, ['role' => [$a->role->key, null], 'unit_id' => [$a->unit_id, null]]);
            $this->recorder->outbox->publish($by->actor(), $a, 'staff.role_taken');
            $a->delete();
        });
    }

    /** Close an account: it can no longer sign in. Only someone who manages staff at every place it holds a role. */
    public function close(User $by, User $user, string $reason): User
    {
        if ($by->is($user)) {
            throw new StaffException('You cannot close your own account.');
        }
        foreach ($user->roleAssignments()->with('role', 'unit')->get() as $a) {
            $this->mustGrant($by, $a->role, $a->unit);
        }
        if (! $this->authz->allows($by, 'staff.manage', $user->roleAssignments()->first()?->unit)) {
            throw new StaffException('You may not manage this account.');
        }
        $user->is_active = false;

        return $this->recorder->save($by->actor(), $user, 'staff.closed', $reason);
    }

    /** "Password and a code": the second step is a code by message instead of (or as well as) the authenticator app. */
    public function setSignInMethod(User $by, User $user, string $method): User
    {
        if (! in_array($method, ['password', 'code'], true)) {
            throw new StaffException('Choose "Password" or "Password and a code".');
        }
        if (! $this->authz->allows($by, 'staff.manage', $user->roleAssignments()->first()?->unit)) {
            throw new StaffException('You may not manage this account.');
        }
        $user->signin_method = $method;

        return $this->recorder->save($by->actor(), $user, 'staff.signin_method_changed');
    }

    private function mustGrant(User $by, Role $role, ChurchUnit $at): void
    {
        if ($at->church_id !== $by->church_id || ! $this->authz->mayGrant($by, $role, $at)) {
            throw new StaffException("You may not give or take the role {$role->name} at {$at->name}.");
        }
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
