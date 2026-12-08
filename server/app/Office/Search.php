<?php

namespace App\Office;

use App\Models\ChurchGroup;
use App\Models\ChurchUnit;
use App\Models\Department;
use App\Models\Role;
use App\Models\User;
use App\Security\Authorizer;

/**
 * The search box's records (Ctrl+K): staff, places, departments, groups and roles whose name (or e-mail, or code)
 * holds what was typed, only where the person may look. A few of each, best first.
 */
final class Search
{
    private const EACH = 5;

    public function __construct(private readonly Authorizer $authz) {}

    /** @return list<array{title: string, sub: string, url: string, group: string}> */
    public function find(User $me, string $q): array
    {
        $q = trim($q);
        if (mb_strlen($q) < 2) {
            return [];
        }
        $like = '%'.addcslashes(mb_strtolower($q), '%_\\').'%';
        $church = $me->church_id;
        $levels = config('ecclesia.levels');
        $out = [];

        if ($this->authz->holdsAnywhere($me, 'staff.view')) {
            $units = $this->authz->reach($me, 'staff.view', scoped: true);
            $top = $this->authz->rank($me) >= 80;
            $staff = User::query()->where('church_id', $church)
                ->where(fn ($w) => $w->whereRaw('lower(name) like ?', [$like])->orWhereRaw('lower(email) like ?', [$like]))
                ->whereHas('roleAssignments', fn ($a) => $a->whereIn('unit_id', $units))
                ->when(! $top, fn ($w) => $w->whereDoesntHave('roleAssignments', fn ($a) => $a->whereHas('role', fn ($r) => $r->where('key', 'support'))))
                ->with('roleAssignments.role')->orderBy('name')->limit(self::EACH)->get();
            foreach ($staff as $u) {
                $roles = $u->roleAssignments->map(fn ($a) => $a->role?->name)->filter()->unique()->implode(', ');
                $out[] = ['title' => $u->name, 'sub' => trim($u->email.($roles ? " · {$roles}" : '').($u->is_active ? '' : ' · closed')), 'url' => '/staff?q='.rawurlencode($u->email), 'group' => 'Staff'];
            }
        }

        if ($this->authz->holdsAnywhere($me, 'structure.view')) {
            $units = $this->authz->reach($me, 'structure.view');
            foreach (ChurchUnit::query()->where('church_id', $church)->whereIn('id', $units)
                ->where(fn ($w) => $w->whereRaw('lower(name) like ?', [$like])->orWhereRaw('lower(code) like ?', [$like]))
                ->orderBy('name')->limit(self::EACH)->get() as $u) {
                $out[] = ['title' => $u->name, 'sub' => ($levels[$u->level] ?? $u->level)." · {$u->code}".($u->is_active ? '' : ' · closed'), 'url' => '/structure?unit='.$u->id, 'group' => 'Places'];
            }
        }

        if ($this->authz->holdsAnywhere($me, 'departments.view')) {
            foreach (Department::query()->where('church_id', $church)->whereRaw('lower(name) like ?', [$like])->orderBy('name')->limit(self::EACH)->get() as $d) {
                $out[] = ['title' => $d->name, 'sub' => 'Department'.($d->is_active ? '' : ' · closed'), 'url' => '/departments', 'group' => 'Departments & groups'];
            }
        }

        if ($this->authz->holdsAnywhere($me, 'groups.view')) {
            $units = $this->authz->reach($me, 'groups.view', scoped: true);
            foreach (ChurchGroup::query()->where('church_id', $church)->whereIn('unit_id', $units)->whereRaw('lower(name) like ?', [$like])
                ->with('unit')->orderBy('name')->limit(self::EACH)->get() as $g) {
                $out[] = ['title' => $g->name, 'sub' => ucfirst($g->kind).' at '.($g->unit?->name ?? '?').($g->is_active ? '' : ' · closed'), 'url' => '/departments', 'group' => 'Departments & groups'];
            }
        }

        if ($this->authz->holdsAnywhere($me, 'staff.view') || $this->authz->holdsAnywhere($me, 'roles.manage')) {
            foreach (Role::query()->where('church_id', $church)->whereRaw('lower(name) like ?', [$like])->where('key', '!=', 'support')
                ->orderByDesc('rank')->orderBy('name')->limit(self::EACH)->get() as $r) {
                $out[] = ['title' => $r->name, 'sub' => 'Role'.($r->is_active ? '' : ' · closed'), 'url' => '/roles', 'group' => 'Roles'];
            }
        }

        return $out;
    }
}
