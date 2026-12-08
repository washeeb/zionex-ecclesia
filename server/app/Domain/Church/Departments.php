<?php

namespace App\Domain\Church;

use App\Models\ChurchGroup;
use App\Models\ChurchUnit;
use App\Models\Department;
use App\Models\User;
use App\Security\Authorizer;
use App\Security\Scope;
use Illuminate\Support\Str;
use ZionEX\Platform\Audit\Recorder;

/**
 * Departments (set once for the church, at head office) and groups (at an assembly, under a department or on their
 * own). They close, never delete. Members, leaders' lists and group attendance come with parts 2 and 4.
 */
final class Departments
{
    /** Offered in the first-run wizard (part 1c); the church ticks the ones it has. */
    public const SUGGESTED = ['Youth', 'Women', 'Men', 'Children', 'Music', 'Ushering', 'Evangelism', 'Media', 'Welfare', 'Prayer'];

    public function __construct(private readonly Recorder $recorder, private readonly Authorizer $authz) {}

    public function add(User $by, string $name, ?string $code = null): Department
    {
        $this->must($by, 'departments.manage');
        $name = $this->name($name);
        $code = strtoupper(trim($code ?: Str::limit(Str::upper(Str::slug($name, '')), 12, '')));
        if (Department::query()->where('church_id', $by->church_id)->where(fn ($q) => $q->where('code', $code)->orWhereRaw('lower(name) = ?', [mb_strtolower($name)]))->exists()) {
            throw new StructureException("There is already a department called {$name} or with the code {$code}.");
        }

        return $this->recorder->save($by->actor(), new Department(['church_id' => $by->church_id, 'name' => $name, 'code' => $code]), 'department.created');
    }

    public function renameDepartment(User $by, Department $department, string $name): Department
    {
        $this->must($by, 'departments.manage');
        $department->name = $this->name($name);

        return $this->recorder->save($by->actor(), $department, 'department.renamed');
    }

    /** Close a department once its groups are closed. Roles held for it stay on record but give nothing new. */
    public function closeDepartment(User $by, Department $department, string $reason): Department
    {
        $this->must($by, 'departments.manage');
        if (ChurchGroup::query()->where('department_id', $department->id)->where('is_active', true)->exists()) {
            throw new StructureException("{$department->name} still has open groups. Close them first.");
        }
        $department->is_active = false;

        return $this->recorder->save($by->actor(), $department, 'department.closed', $reason);
    }

    public function addGroup(User $by, ChurchUnit $assembly, string $name, ?Department $department = null, string $kind = 'group'): ChurchGroup
    {
        if ($assembly->level !== 'assembly' || ! $assembly->is_active) {
            throw new StructureException('Groups meet at an open assembly. Choose one.');
        }
        if ($department && (! $department->is_active || $department->church_id !== $assembly->church_id)) {
            throw new StructureException('Choose an open department.');
        }
        if (! isset(ChurchGroup::KINDS[$kind])) {
            throw new StructureException('Choose what kind of group it is.');
        }
        $this->must($by, 'groups.manage', $department ? Scope::department($assembly, $department) : Scope::place($assembly));

        return $this->recorder->save($by->actor(), new ChurchGroup(['church_id' => $assembly->church_id, 'unit_id' => $assembly->id,
            'department_id' => $department?->id, 'name' => $this->name($name), 'kind' => $kind]), 'group.created');
    }

    public function renameGroup(User $by, ChurchGroup $group, string $name): ChurchGroup
    {
        $this->must($by, 'groups.manage', Scope::group($group));
        $group->name = $this->name($name);

        return $this->recorder->save($by->actor(), $group, 'group.renamed');
    }

    public function closeGroup(User $by, ChurchGroup $group, string $reason): ChurchGroup
    {
        $this->must($by, 'groups.manage', Scope::group($group));
        $group->is_active = false;

        return $this->recorder->save($by->actor(), $group, 'group.closed', $reason);
    }

    private function must(User $by, string $permission, ?Scope $at = null): void
    {
        if (! $this->authz->allows($by, $permission, $at)) {
            throw new StructureException('You may not do that here.');
        }
    }

    private function name(string $name): string
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100) {
            throw new StructureException('Give it a name of up to 100 characters.');
        }

        return $name;
    }
}
