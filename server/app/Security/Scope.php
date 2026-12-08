<?php

namespace App\Security;

use App\Models\ChurchGroup;
use App\Models\ChurchUnit;
use App\Models\Department;

/**
 * Where an action happens: a place, optionally one department there, or one group. A role held for a department
 * covers that department only; one held for a group covers that group only. A role held at a place with neither
 * covers everything there.
 */
final class Scope
{
    public function __construct(public readonly ChurchUnit $unit, public readonly ?string $departmentId = null, public readonly ?string $groupId = null) {}

    public static function place(ChurchUnit $unit): self
    {
        return new self($unit);
    }

    public static function department(ChurchUnit $unit, Department $department): self
    {
        return new self($unit, $department->id);
    }

    public static function group(ChurchGroup $group): self
    {
        return new self($group->unit, $group->department_id, $group->id);
    }

    public function kind(): string
    {
        return $this->groupId ? 'group' : ($this->departmentId ? 'department' : 'place');
    }
}
