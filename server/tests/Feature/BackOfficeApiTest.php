<?php

use App\Domain\Church\ChurchStructure;
use App\Domain\Church\Departments;
use App\Domain\Licensing\Licence;
use App\Domain\Staff\StaffService;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

// The back-office API (part 1c): what each screen reads and changes, and who may.

/** Head office > Tamale District > Lamashegu; Accra District beside it; a district pastor at Tamale. */
function districtChurch(): array
{
    [$church, $super] = withOwner();
    $s = app(ChurchStructure::class);
    $tamale = $s->add($super->actor(), $church->headOffice(), 'district', 'Tamale District');
    $lamashegu = $s->add($super->actor(), $tamale, 'assembly', 'Lamashegu Assembly');
    $accra = $s->add($super->actor(), $church->headOffice(), 'district', 'Accra District');
    $pastor = app(StaffService::class)->add($super, 'District Pastor', 'pastor@example.test', 'Pastor-password-1', 'district_pastor', $tamale);

    return [$church, $super, $tamale, $lamashegu, $accra, $pastor];
}

it('shows the sign-in page the church name and logo, and keeps the logo to safe pictures', function () {
    Storage::fake('local');
    [, $super] = withOwner();

    $this->getJson('/api/public')->assertOk()->assertJson(['installed' => true, 'name' => 'Grace Chapel International', 'has_logo' => false]);
    $this->get('/api/church/logo')->assertNotFound();

    $this->actingAs($super)->post('/api/church/logo', ['logo' => UploadedFile::fake()->create('logo.svg', 10, 'image/svg+xml')], ['Accept' => 'application/json'])
        ->assertUnprocessable();
    $this->actingAs($super)->post('/api/church/logo', ['logo' => UploadedFile::fake()->image('logo.png', 200, 200)], ['Accept' => 'application/json'])
        ->assertOk()->assertJson(['has_logo' => true]);
    $this->get('/api/church/logo')->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
});

it('changes the church details, and keeps the levels it uses in step with its structure', function () {
    [$church, $super, $tamale, , , $pastor] = districtChurch();

    $this->actingAs($super)->patchJson('/api/church', ['phone' => '0302000000', 'uses_areas' => false])->assertOk()->assertJson(['uses_areas' => false]);
    $this->actingAs($super)->postJson('/api/units', ['parent_id' => $church->headOffice()->id, 'level' => 'area', 'name' => 'Northern Area'])
        ->assertUnprocessable()->assertJsonFragment(['message' => 'Areas are switched off for this church. Switch them on in the church\'s details first.']);
    $this->actingAs($super)->patchJson('/api/church', ['uses_districts' => false])->assertUnprocessable();
    $this->actingAs($pastor)->patchJson('/api/church', ['name' => 'Mine'])->assertUnprocessable();
});

it('runs the set-up wizard for the super admin only', function () {
    [, $super, , , , $pastor] = districtChurch();

    $this->actingAs($super)->getJson('/api/setup')->assertOk()
        ->assertJson(['completed_at' => null, 'steps' => ['licence' => true, 'structure' => true, 'departments' => false, 'second_step' => false]]);
    $this->actingAs($pastor)->getJson('/api/setup')->assertForbidden();
    $this->actingAs($super)->postJson('/api/setup/finish')->assertOk();
    expect($this->actingAs($super)->getJson('/api/setup')->json('completed_at'))->not->toBeNull();
    $this->actingAs($super)->postJson('/api/setup/test-email')->assertOk()->assertJson(['sent_to' => 'owner@example.test']);
});

it('shows the structure each person covers, with the places above by name only', function () {
    [$church, $super, $tamale, $lamashegu, $accra, $pastor] = districtChurch();

    $units = collect($this->actingAs($pastor)->getJson('/api/units')->assertOk()->json())->keyBy('name');
    expect($units->keys()->sort()->values()->all())->toBe(['Head office', 'Lamashegu Assembly', 'Tamale District'])
        ->and($units['Head office']['can_view'])->toBeFalse()
        ->and($units['Lamashegu Assembly']['can_view'])->toBeTrue()
        ->and($units['Tamale District']['can_add_under'])->toBeFalse(); // district pastors do not change the structure
    $this->actingAs($pastor)->postJson('/api/units', ['parent_id' => $tamale->id, 'level' => 'assembly', 'name' => 'New'])->assertForbidden();

    $this->actingAs($super)->postJson("/api/units/{$tamale->id}/close", ['reason' => 'Merged'])->assertUnprocessable(); // still has an assembly
    $this->actingAs($super)->postJson("/api/units/{$accra->id}/close", ['reason' => 'Merged'])->assertOk()->assertJson(['is_active' => false]);
    $this->actingAs($super)->postJson("/api/units/{$church->headOffice()->id}/close", ['reason' => 'x'])->assertUnprocessable();
});

it('adds staff who must choose their own password before anything else', function () {
    [, $super, $tamale] = districtChurch();

    $id = $this->actingAs($super)->postJson('/api/staff', ['name' => 'Ama Secretary', 'email' => 'ama@example.test', 'password' => 'Starting-pass-1',
        'role' => 'secretary', 'unit_id' => $tamale->id])->assertCreated()->assertJson(['must_change_password' => true])->json('id');
    expect(DB::table('audit_events')->where('action', 'staff.created')->where('subject_id', $id)->exists())->toBeTrue();
    auth()->logout();

    $this->postJson('/auth/sign-in', ['email' => 'ama@example.test', 'password' => 'Starting-pass-1'])->assertJson(['step' => 'change_password']);
    $this->getJson('/api/units')->assertForbidden()->assertJson(['must_change_password' => true]);
    $this->putJson('/api/account/password', ['current' => 'Starting-pass-1', 'password' => 'Starting-pass-1', 'password_confirmation' => 'Starting-pass-1'])
        ->assertUnprocessable();
    $this->putJson('/api/account/password', ['current' => 'Starting-pass-1', 'password' => 'My-own-password-9', 'password_confirmation' => 'My-own-password-9'])
        ->assertOk();
    $this->getJson('/api/units')->assertOk();
});

it('lists staff where the person may see them, and gives and takes roles within their reach', function () {
    [$church, $super, $tamale, $lamashegu, $accra, $pastor] = districtChurch();
    $staff = app(StaffService::class);
    $staff->add($super, 'Accra Sec', 'accra@example.test', 'Accra-password-1', 'secretary', $accra);
    $elder = $staff->add($pastor, 'Elder', 'elder@example.test', 'Elder-password-12', 'elder', $lamashegu);

    $names = collect($this->actingAs($pastor)->getJson('/api/staff')->assertOk()->json())->pluck('name')->sort()->values()->all();
    expect($names)->toBe(['District Pastor', 'Elder']);

    $this->actingAs($pastor)->postJson("/api/staff/{$elder->id}/roles", ['role' => 'deacon', 'unit_id' => $lamashegu->id])->assertOk();
    $this->actingAs($pastor)->postJson("/api/staff/{$elder->id}/roles", ['role' => 'deacon', 'unit_id' => $accra->id])->assertUnprocessable();
    $deacon = $elder->roleAssignments()->whereHas('role', fn ($q) => $q->where('key', 'deacon'))->first();
    $this->actingAs($pastor)->deleteJson("/api/role-assignments/{$deacon->id}")->assertOk();

    $this->actingAs($pastor)->putJson("/api/staff/{$elder->id}/password", ['password' => 'Temporary-pass-1'])->assertOk()->assertJson(['must_change_password' => true]);
    $this->actingAs($pastor)->postJson("/api/staff/{$super->id}/close", ['reason' => 'x'])->assertUnprocessable();
});

it('tells the super admin when the support account signs in, and lets them switch it off', function () {
    [$church, $super] = withOwner();
    $staff = app(StaffService::class);
    $support = $staff->supportAccount($church, 'SyncLytics Support', 'support@example.test', 'Support-password-1');
    $support->saveAppAuthenticationSecret(null);

    $this->postJson('/auth/sign-in', ['email' => 'support@example.test', 'password' => 'Support-password-1'])->assertOk();
    $this->postJson('/auth/sign-out')->assertOk();

    $bell = $this->actingAs($super)->getJson('/api/notifications')->assertOk()->json();
    expect($bell['unread'])->toBe(1)->and($bell['items'][0]['kind'])->toBe('support_signed_in');
    $this->actingAs($super)->postJson('/api/notifications/read')->assertOk()->assertJson(['unread' => 0]);

    $listed = collect($this->actingAs($super)->getJson('/api/staff')->json())->firstWhere('is_support', true);
    expect($listed['name'])->toBe('SyncLytics Support');
    $this->actingAs($super)->postJson("/api/staff/{$support->id}/close", ['reason' => 'Not needed'])->assertOk()->assertJson(['is_active' => false]);
});

it('lets a manager clear the second step of someone who lost their phone', function () {
    [$church, $super, , $lamashegu, , $pastor] = districtChurch();
    $pastor->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');

    $this->actingAs($super)->postJson("/api/staff/{$pastor->id}/reset-two-step", ['reason' => 'Lost phone'])->assertOk()->assertJson(['two_step' => []]);
    expect(User::query()->find($pastor->id)->getAppAuthenticationSecret())->toBeNull()
        ->and(DB::table('audit_events')->where('action', 'staff.two_step_reset')->value('changes'))->not->toContain('JBSWY3DPEHPK3PXP');
});

it('offers only permissions whose screens are built, and hides the support role', function () {
    [, $super, , , , $pastor] = districtChurch();

    $roles = $this->actingAs($super)->getJson('/api/roles')->assertOk()->json();
    $keys = collect($roles['permissions'])->pluck('key');
    expect($keys)->toContain('staff.manage', 'church.manage')->not->toContain('members.view', 'giving.view')
        ->and(collect($roles['roles'])->pluck('key'))->not->toContain('support')->toContain('super_admin', 'group_leader')
        ->and(collect($roles['roles'])->firstWhere('key', 'district_pastor')['later_permissions'])->toBeGreaterThan(0);

    $this->actingAs($super)->postJson('/api/roles', ['name' => 'Protocol', 'permissions' => ['structure.view'], 'scope' => 'place'])->assertCreated();
    $this->actingAs($pastor)->postJson('/api/roles', ['name' => 'Mine', 'permissions' => ['structure.view'], 'scope' => 'place'])->assertUnprocessable();
});

it('shows licence details and the installation code only to licence managers', function () {
    [, $super, , , , $pastor] = districtChurch();

    $this->actingAs($pastor)->getJson('/api/licence')->assertOk()->assertJsonMissingPath('installation_code')->assertJson(['state' => 'active']);
    $this->actingAs($super)->getJson('/api/licence')->assertOk()->assertJsonStructure(['installation_code', 'extras', 'limits']);
    $this->actingAs($pastor)->postJson('/api/licence', ['key' => 'x'])->assertForbidden();
});

it('answers 423 with the reason while there is no licence', function () {
    [$church] = installed();
    $super = app(StaffService::class)->firstSuperAdmin($church, 'Super', 'super@example.test', 'Super-password-1');
    DB::table('licenses')->update(['is_current' => false]);
    Licence::forget();

    $this->actingAs($super)->patchJson('/api/church', ['phone' => '0302000000'])->assertStatus(423)->assertJson(['licence' => 'license_missing']);
    $this->actingAs($super)->getJson('/api/setup')->assertOk()->assertJson(['steps' => ['licence' => false]]);
});

it('shows the audit trail, newest first, to those allowed, and confirms nothing was altered', function () {
    [, $super, , , , $pastor] = districtChurch();
    app(Departments::class)->add($super, 'Youth');

    $events = $this->actingAs($super)->getJson('/api/audit?action=department.')->assertOk()->json('events');
    expect($events)->toHaveCount(1)->and($events[0]['changes']['name'][1] ?? null)->toBe('Youth');
    $this->actingAs($super)->getJson('/api/audit/verify')->assertOk()->assertJson(['ok' => true]);
    $this->actingAs($pastor)->getJson('/api/audit')->assertForbidden();
});

it('tells the menu what the person may open', function () {
    [, $super, , , , $pastor] = districtChurch();

    $access = $this->actingAs($pastor)->getJson('/api/account/access')->assertOk()->json();
    expect($access['permissions'])->toContain('staff.view', 'groups.manage')->not->toContain('audit.view')
        ->and($access['church_wide'])->toBe([])->and($access['rank'])->toBe(0);
    expect($this->actingAs($super)->getJson('/api/account/access')->json('rank'))->toBe(90);
});

it('serves the back office at /app for every page path', function () {
    $this->get('/')->assertRedirect('/app/');
    $index = public_path('app-build/index.html');
    $had = is_file($index);
    if (! $had) {
        @mkdir(dirname($index), 0777, true);
        file_put_contents($index, '<!doctype html><div id="root"></div>');
    }
    try {
        $this->get('/app/staff')->assertOk()->assertHeader('Content-Type', 'text/html; charset=UTF-8');
    } finally {
        if (! $had) {
            unlink($index);
        }
    }
});
