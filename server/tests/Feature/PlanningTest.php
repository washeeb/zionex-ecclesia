<?php

use App\Domain\Attendance\Services;
use App\Domain\Church\Departments;
use App\Domain\Groups\Groups;
use App\Domain\Members\Members;
use App\Domain\Planning\PlanningException;
use App\Domain\Planning\Rotas;
use App\Domain\Planning\ServicePlans;
use App\Domain\Staff\StaffService;
use App\Models\ChurchUnit;
use App\Models\RotaSlot;
use App\Security\Scope;
use Carbon\CarbonImmutable;

// Part 5b: service plans and their order of service, the song library, ministry rotas.

/** Lamashegu with a Sunday service, four members, and a Youth department. */
function planningAtLamashegu(): array
{
    [$church, $owner, $district, $lamashegu, $bolga] = churchWithAssemblies();
    $sunday = app(Services::class)->addTime($owner, $lamashegu, 'Sunday service', 0, '09:00', false);
    $add = fn ($first, $at = null) => app(Members::class)->add($owner, $at ?? $lamashegu, ['first_name' => $first, 'last_name' => 'Mensah'], stage('member'));
    [$ama, $kofi, $esi, $yaw] = [$add('Ama'), $add('Kofi'), $add('Esi'), $add('Yaw')];
    $youth = app(Departments::class)->add($owner, 'Youth');
    $next = CarbonImmutable::today()->next(0);

    return compact('church', 'owner', 'district', 'lamashegu', 'bolga', 'sunday', 'ama', 'kofi', 'esi', 'yaw', 'youth', 'next');
}

it('plans a service, keeps its order of service, and starts the next one from it', function () {
    ['owner' => $owner, 'lamashegu' => $lamashegu, 'sunday' => $sunday, 'ama' => $ama, 'next' => $next] = planningAtLamashegu();
    $plans = app(ServicePlans::class);

    expect(fn () => $plans->plan($owner, $lamashegu, $next->addDay()->toDateString(), $sunday, null, null))->toThrow(PlanningException::class, 'Sundays')
        ->and(fn () => $plans->plan($owner, $lamashegu, $next->subWeeks(2)->toDateString(), null, 'Old', null))->toThrow(PlanningException::class, 'from today');
    $plan = $plans->plan($owner, $lamashegu, $next->toDateString(), $sunday, null, null);
    expect($plan->title)->toBe('Sunday service')->and($plan->starts_at)->toBe('09:00')
        ->and(fn () => $plans->plan($owner, $lamashegu, $next->toDateString(), $sunday, null, null))->toThrow(PlanningException::class, 'already has a plan');

    $song = $plans->saveSong($owner, null, ['title' => 'Great is Thy faithfulness', 'song_key' => 'D']);
    expect(fn () => $plans->saveSong($owner, null, ['title' => 'great is thy faithfulness']))->toThrow(PlanningException::class, 'already in the library');
    $one = $plans->addItem($owner, $plan, ['kind' => 'song', 'song_id' => $song->id, 'member_id' => $ama->id, 'minutes' => 6]);
    $plans->addItem($owner, $plan, ['kind' => 'prayer', 'led_by' => 'Elder Boateng (guest)']);
    $three = $plans->addItem($owner, $plan, ['kind' => 'sermon', 'title' => 'Walking by faith', 'led_by' => 'Rev. Owusu', 'minutes' => 40]);
    expect($one->title)->toBe('Great is Thy faithfulness')
        ->and(fn () => $plans->addItem($owner, $plan, ['kind' => 'dance']))->toThrow(PlanningException::class);

    $plans->move($owner, $three->fresh(), -1);
    $plans->removeItem($owner, $one->fresh());
    expect($plan->items()->pluck('title')->all())->toBe(['Walking by faith', 'Prayer'])
        ->and($plan->items()->pluck('position')->all())->toBe([1, 2]);

    // Next Sunday starts from this one.
    $later = $plans->plan($owner, $lamashegu, $next->addWeek()->toDateString(), $sunday, null, null);
    expect($plans->previous($later)?->id)->toBe($plan->id);
    $plans->copyFrom($owner, $later, $plan);
    expect($later->items()->count())->toBe(2)->and(fn () => $plans->copyFrom($owner, $later, $plan))->toThrow(PlanningException::class, 'already has');

    $this->actingAs($owner)->getJson("/api/service-plans/{$plan->id}")->assertOk()->assertJsonCount(2, 'items')->assertJsonPath('items.0.title', 'Walking by faith');
    $this->actingAs($owner)->getJson('/api/songs')->assertOk()->assertJsonPath('rows.0.title', 'Great is Thy faithfulness');
});

it('fills a rota in turn from its team and keeps people off two duties on one day', function () {
    ['owner' => $owner, 'lamashegu' => $lamashegu, 'ama' => $ama, 'kofi' => $kofi, 'esi' => $esi, 'yaw' => $yaw, 'next' => $next] = planningAtLamashegu();
    $rotas = app(Rotas::class);

    $ushers = $rotas->add($owner, $lamashegu, null, 'Ushers', 0, 2);
    $sound = $rotas->add($owner, $lamashegu, null, 'Sound desk', 0, 1);
    expect(fn () => $rotas->add($owner, $lamashegu, null, 'ushers', 0, 1))->toThrow(PlanningException::class, 'already has')
        ->and(fn () => $rotas->fill($owner, $ushers, $next->toDateString(), 2))->toThrow(PlanningException::class, 'team first');
    $rotas->addToTeam($owner, $ushers, [$ama, $kofi, $esi]);
    $rotas->addToTeam($owner, $sound, [$ama]);

    // Ama is on the sound desk on the first Sunday, so the ushers that day are the others.
    $rotas->assign($owner, $sound, $ama, $next->toDateString(), 'Mixer');
    expect($rotas->fill($owner, $ushers, $next->toDateString(), 3))->toBe(6);
    $by = fn ($day) => RotaSlot::query()->where('rota_id', $ushers->id)->whereDate('on', $day)->with('member')->get()->map(fn ($s) => $s->member->first_name)->sort()->values()->all();
    expect($by($next))->toBe(['Esi', 'Kofi'])
        ->and(count($by($next->addWeek())))->toBe(2)->and($by($next->addWeek()))->toContain('Ama')
        ->and(RotaSlot::query()->where('rota_id', $ushers->id)->count())->toBe(6);

    // Filling again adds nobody; someone who cannot come leaves a gap that the next fill takes.
    expect($rotas->fill($owner, $ushers, $next->toDateString(), 3))->toBe(0);
    $gap = RotaSlot::query()->where('rota_id', $ushers->id)->whereDate('on', $next->addWeeks(2))->first();
    $rotas->setStatus($owner, $gap, 'declined');
    expect($rotas->fill($owner, $ushers, $next->toDateString(), 3))->toBe(1)
        ->and(fn () => $rotas->addToTeam($owner, $ushers, [$yaw->fresh()->forceFill(['unit_id' => app(ChurchUnit::class)->newQuery()->where('name', 'Bolgatanga Assembly')->value('id')])]))
        ->toThrow(PlanningException::class, 'not an active member');

    // The plan for that Sunday shows who serves.
    $plan = app(ServicePlans::class)->plan($owner, $lamashegu, $next->toDateString(), null, 'Sunday service', '09:00');
    $this->actingAs($owner)->getJson("/api/service-plans/{$plan->id}")->assertOk()->assertJsonCount(3, 'serving');
    $this->actingAs($owner)->getJson("/api/rotas/{$ushers->id}")->assertOk()->assertJsonCount(3, 'team')->assertJsonPath('days.0.on', $next->toDateString());
});

it('lets a department head keep their department\'s rotas, and nobody else\'s', function () {
    ['owner' => $owner, 'lamashegu' => $lamashegu, 'bolga' => $bolga, 'youth' => $youth, 'ama' => $ama, 'kofi' => $kofi] = planningAtLamashegu();
    $rotas = app(Rotas::class);
    $head = app(StaffService::class)->add($owner, 'Youth Head', 'youth@example.test', 'Youth-password-1', 'department_head', Scope::department($lamashegu, $youth));
    $elder = staffWith($owner, 'elder', $lamashegu, 'elder@example.test');

    $youthRota = $rotas->add($head, $lamashegu, $youth, 'Youth worship team', 6, 2);
    expect(fn () => $rotas->add($head, $lamashegu, null, 'Ushers', 0, 2))->toThrow(PlanningException::class, 'may not')
        ->and(fn () => $rotas->add($head, $bolga, $youth, 'Bolga youth', 0, 1))->toThrow(PlanningException::class, 'may not');

    // The team comes from those serving in the department.
    app(Groups::class)->joinDepartment($owner, $youth, $ama, 'member');
    app(Groups::class)->joinDepartment($owner, $youth, $kofi, 'leader');
    expect($rotas->teamFromDepartment($head, $youthRota))->toBe(2);

    $ushers = $rotas->add($owner, $lamashegu, null, 'Ushers', 0, 2);
    $this->actingAs($elder)->getJson('/api/rotas')->assertOk()->assertJsonCount(2, 'rows')->assertJsonPath('can_add', false);
    $this->actingAs($head)->getJson("/api/rotas/{$ushers->id}")->assertNotFound();
    $this->actingAs($elder)->postJson("/api/rotas/{$youthRota->id}/fill", ['from' => today()->toDateString(), 'weeks' => 2])->assertStatus(422);
    $this->actingAs($head)->postJson("/api/rotas/{$youthRota->id}/fill", ['from' => today()->toDateString(), 'weeks' => 2])->assertOk()->assertJsonPath('added', 4);
});
