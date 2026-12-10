<?php

namespace App\Domain\Church;

use App\Domain\Licensing\Licence;
use App\Domain\Members\JourneyStages;
use App\Models\Church;
use App\Models\ChurchUnit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use ZionEX\Platform\Audit\Actor;
use ZionEX\Platform\Audit\Recorder;

/**
 * The church's structure: one head office, then areas, districts and assemblies below it. Every level below head
 * office is optional, so a single church is head office plus one assembly, and a district can sit straight under
 * head office. Units are deactivated, never deleted, so history keeps its place.
 */
final class ChurchStructure
{
    public function __construct(private readonly Recorder $recorder, private readonly Licence $licence) {}

    /** First run: the church, its head office and this installation's id. Runs before any licence exists. */
    public function install(string $name, string $currency = 'GHS', string $timezone = 'Africa/Accra'): Church
    {
        if (Church::query()->exists()) {
            throw new StructureException('This installation already has a church. Each installation serves one church or denomination.');
        }

        return Licence::bypass(fn () => DB::transaction(function () use ($name, $currency, $timezone) {
            DB::table('system_meta')->insertOrIgnore(['key' => 'installation_id', 'value' => (string) Str::uuid7(), 'updated_at' => now()]);
            $church = new Church(['name' => trim($name), 'code' => Church::suggestCode($name), 'currency' => strtoupper($currency), 'timezone' => $timezone]);
            $church->id = (string) Str::uuid7();
            $actor = Actor::system($church->id, 'Installer', 'cli');
            $this->recorder->save($actor, $church, 'church.created');
            $this->recorder->save($actor, new ChurchUnit(['church_id' => $church->id, 'level' => 'head_office', 'name' => 'Head office', 'code' => 'HQ']), 'church_unit.created');
            app(JourneyStages::class)->seed($actor, $church);

            return $church;
        }));
    }

    public function add(Actor $actor, ChurchUnit $parent, string $level, string $name, ?string $code = null): ChurchUnit
    {
        if (! isset(ChurchUnit::RANK[$level]) || $level === 'head_office') {
            throw new StructureException('Choose an area, a district or an assembly.');
        }
        if (ChurchUnit::RANK[$parent->level] >= ChurchUnit::RANK[$level]) {
            throw new StructureException(ucfirst($this->levelName($level, true)).' cannot sit under '.$this->levelName($parent->level, true).'.');
        }
        $church = $parent->church;
        if (($level === 'area' && ! $church->uses_areas) || ($level === 'district' && ! $church->uses_districts)) {
            throw new StructureException(ucfirst($this->levelName($level)).'s are switched off for this church. Switch them on in the church\'s details first.');
        }
        if (! $parent->is_active) {
            throw new StructureException("{$parent->name} is closed. Reopen it first, or choose another place.");
        }
        if ($level === 'assembly') {
            $this->licence->assertWithin('branches', ChurchUnit::query()->where('level', 'assembly')->where('is_active', true)->count(), 'assemblies');
        }
        $code = strtoupper(trim($code ?: $this->codeFor($parent->church_id, $name)));
        if (ChurchUnit::query()->where('church_id', $parent->church_id)->where('code', $code)->exists()) {
            throw new StructureException("The code {$code} is already used. Choose another.");
        }

        return $this->recorder->save($actor, new ChurchUnit(['church_id' => $parent->church_id, 'parent_id' => $parent->id, 'level' => $level,
            'name' => trim($name), 'code' => $code]), 'church_unit.created');
    }

    public function rename(Actor $actor, ChurchUnit $unit, string $name): ChurchUnit
    {
        $unit->name = trim($name);

        return $this->recorder->save($actor, $unit, 'church_unit.renamed');
    }

    /** Close a unit. Head office stays open, and a unit with open units under it closes only after them. */
    public function close(Actor $actor, ChurchUnit $unit, string $reason): ChurchUnit
    {
        if ($unit->level === 'head_office') {
            throw new StructureException('Head office cannot be closed.');
        }
        if ($unit->children()->where('is_active', true)->exists()) {
            throw new StructureException("Close or move the places under {$unit->name} first.");
        }
        $unit->is_active = false;

        return $this->recorder->save($actor, $unit, 'church_unit.closed', $reason);
    }

    public function reopen(Actor $actor, ChurchUnit $unit): ChurchUnit
    {
        if ($unit->parent && ! $unit->parent->is_active) {
            throw new StructureException("Reopen {$unit->parent->name} first.");
        }
        if ($unit->level === 'assembly') {
            $this->licence->assertWithin('branches', ChurchUnit::query()->where('level', 'assembly')->where('is_active', true)->count(), 'assemblies');
        }
        $unit->is_active = true;

        return $this->recorder->save($actor, $unit, 'church_unit.reopened');
    }

    private function levelName(string $level, bool $withArticle = false): string
    {
        $n = strtolower(config("zoe.levels.{$level}", $level));

        return $withArticle ? ($level === 'head_office' ? $n : (in_array($n[0], ['a', 'e', 'i', 'o', 'u'], true) ? "an {$n}" : "a {$n}")) : $n;
    }

    /** A short code from the name (ADENTA from "Adenta Assembly"), made unique with a number. */
    private function codeFor(string $churchId, string $name): string
    {
        $words = array_values(array_diff(preg_split('/[^A-Za-z0-9]+/', strtoupper($name), -1, PREG_SPLIT_NO_EMPTY), ['ASSEMBLY', 'DISTRICT', 'AREA', 'CHURCH', 'THE', 'OF']));
        $base = substr(implode('', $words ?: ['UNIT']), 0, 12);
        $code = $base;
        for ($i = 2; ChurchUnit::query()->where('church_id', $churchId)->where('code', $code)->exists(); $i++) {
            $code = substr($base, 0, 10).$i;
        }

        return $code;
    }
}
