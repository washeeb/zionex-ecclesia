<?php

use App\Domain\Church\ChurchStructure;
use App\Domain\Church\Departments;
use App\Domain\Licensing\Licence;
use App\Domain\Staff\StaffService;
use App\Http\Middleware\SignOutWhenIdle;
use App\Models\ProblemReport;
use App\Notifications\ProblemReported;
use App\Support\Spreadsheet;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

// The ZionEX office frame for Ecclesia: menu, own settings, Church Portal, search, Report a problem, Export, idle sign-out.

/** Head office > Tamale District > Lamashegu; Accra District beside it; a district pastor at Tamale. */
function frameChurch(): array
{
    [$church, $super] = withOwner();
    $s = app(ChurchStructure::class);
    $tamale = $s->add($super->actor(), $church->headOffice(), 'district', 'Tamale District');
    $s->add($super->actor(), $tamale, 'assembly', 'Lamashegu Assembly');
    $accra = $s->add($super->actor(), $church->headOffice(), 'district', 'Accra District');
    $staff = app(StaffService::class);
    $pastor = $staff->add($super, 'District Pastor', 'pastor@example.test', 'Pastor-password-1', 'district_pastor', $tamale);
    $accraPastor = $staff->add($super, 'Accra Pastor', 'accra@example.test', 'Accra-password-1', 'district_pastor', $accra);

    return [$church, $super, $pastor, $accraPastor];
}

function labels(array $menu): array
{
    return collect($menu['tabs'])->flatMap(fn ($t) => collect($t['sections'])->flatMap(fn ($s) => collect($s['groups'])->flatMap(fn ($g) => collect($g['items'])->pluck('label'))))->all();
}

it('gives each person the menu they may use, and the Church Portal and to-do count', function () {
    [, $super, $pastor] = frameChurch();

    $mine = $this->actingAs($super)->getJson('/api/shell')->assertOk()
        ->assertJsonPath('church.name', 'Grace Chapel International')->assertJsonPath('prefs.look', 'side')->assertJsonPath('idle_minutes', 0)->json();
    expect(labels($mine['menu']))->toContain('Places', 'Staff', 'Church details', 'Set-up', 'Audit trail', 'Licence')
        ->and(collect($mine['menu']['create'])->flatMap(fn ($g) => collect($g['items'])->pluck('url'))->all())->toContain('/staff?new=1', '/structure?new=1')
        ->and($mine['todo']['count'])->toBeGreaterThan(0); // set-up not finished

    $theirs = $this->actingAs($pastor)->getJson('/api/shell')->assertOk()->json();
    expect(labels($theirs['menu']))->toContain('Places', 'Staff')->not->toContain('Set-up', 'Audit trail', 'Licence', 'Church details');

    $portal = $this->actingAs($super)->getJson('/api/portal')->assertOk()->json();
    expect(collect($portal['reminders'])->pluck('url'))->toContain('/setup')
        ->and(collect($portal['figures'])->firstWhere('label', 'Districts')['value'])->toBe(2)
        ->and(collect($portal['figures'])->firstWhere('label', 'Staff')['value'])->toBe(3);
    $theirPortal = $this->actingAs($pastor)->getJson('/api/portal')->assertOk()->json();
    expect(collect($theirPortal['reminders'])->pluck('url'))->not->toContain('/setup', '/licence');
});

it('keeps each person\'s look, appearance, portal and favourites, unaudited', function () {
    [, $super] = frameChurch();
    $before = DB::table('audit_events')->count();

    $this->actingAs($super)->putJson('/api/prefs', ['look' => 'top', 'appearance' => 'dark'])->assertOk()->assertJson(['look' => 'top', 'appearance' => 'dark']);
    $this->actingAs($super)->putJson('/api/prefs', ['look' => 'sideways'])->assertUnprocessable();
    $this->actingAs($super)->putJson('/api/prefs', ['portal' => ['cols' => 3, 'panels' => [['id' => 'reminders', 'col' => 0, 'hidden' => false]],
        'tiles' => [['url' => 'https://evil.example', 'label' => 'x']]]])->assertUnprocessable();

    $this->actingAs($super)->postJson('/api/favourites', ['url' => '/staff', 'label' => 'Staff'])->assertOk()->assertJsonPath('favourites.0.url', '/staff');
    $this->actingAs($super)->postJson('/api/favourites', ['url' => '/staff?q=a', 'label' => 'Staff'])->assertOk()->assertJsonPath('favourites', []);
    $this->actingAs($super)->postJson('/api/favourites', ['url' => 'javascript:alert(1)', 'label' => 'x'])->assertUnprocessable();

    expect($this->actingAs($super)->getJson('/api/shell')->json('prefs'))->toMatchArray(['look' => 'top', 'appearance' => 'dark'])
        ->and(DB::table('audit_events')->count())->toBe($before);
});

it('searches only where the person may look', function () {
    [$church, $super, $pastor] = frameChurch();
    app(Departments::class)->add($super, 'Music Ministry');

    $all = collect($this->actingAs($super)->getJson('/api/search?q=pastor')->assertOk()->json('results'));
    expect($all->where('group', 'Staff')->pluck('title')->all())->toContain('District Pastor', 'Accra Pastor');

    $theirs = collect($this->actingAs($pastor)->getJson('/api/search?q=pastor')->json('results'));
    expect($theirs->where('group', 'Staff')->pluck('title')->all())->toContain('District Pastor')->not->toContain('Accra Pastor');
    expect(collect($this->actingAs($pastor)->getJson('/api/search?q=accra')->json('results'))->where('group', 'Places')->all())->toBe([]);
    expect(collect($this->actingAs($super)->getJson('/api/search?q=music')->json('results'))->pluck('title')->all())->toContain('Music Ministry');
    $this->actingAs($super)->getJson('/api/search?q=')->assertUnprocessable();
    expect($this->actingAs($super)->getJson('/api/search?q=%25')->json('results'))->toBe([]);
});

it('takes a problem report with a picture, rings support, and works while the licence is read-only', function () {
    Storage::fake('local');
    Notification::fake();
    [$church, $super, $pastor] = frameChurch();
    $support = app(StaffService::class)->supportAccount($church, 'SyncLytics Support', 'support@example.test', 'Support-password-1');

    $this->actingAs($pastor)->post('/api/problem-reports', ['message' => 'The staff list is empty', 'page' => '/staff',
        'screenshot' => UploadedFile::fake()->image('screen.png', 800, 600)], ['Accept' => 'application/json'])
        ->assertCreated()->assertJsonFragment(['message' => 'Sent to SyncLytics support with the page you were on. For anything urgent, contact '.config('ecclesia.vendor_contact').'.']);
    $report = ProblemReport::query()->firstOrFail();
    Storage::disk('local')->assertExists($report->screenshot_path);
    Notification::assertSentTo($support, ProblemReported::class);
    expect(DB::table('audit_events')->where('action', 'support.problem_reported')->count())->toBe(1);

    // The super admin switches support off, then lets it back in from a report.
    app(StaffService::class)->close($super, $support, 'Not needed now');
    expect($this->actingAs($super)->getJson('/api/shell')->json('can_let_support_connect'))->toBeTrue()
        ->and($this->actingAs($pastor)->getJson('/api/shell')->json('can_let_support_connect'))->toBeFalse();
    $this->actingAs($super)->postJson('/api/problem-reports', ['message' => 'Please look', 'let_support_connect' => true])->assertCreated()
        ->assertJsonFragment(['message' => 'Sent to SyncLytics support with the page you were on. The support account is switched on so support can look; switch it off under Staff when the problem is solved. For anything urgent, contact '.config('ecclesia.vendor_contact').'.']);
    expect($support->fresh()->is_active)->toBeTrue();

    // Read-only: changes are refused, a problem report is not.
    app(Licence::class)->activate($super->actor(), licenceKey(['expires_at' => now()->subDays(30)->toDateString(), 'grace_days' => 1]));
    Licence::forget();
    $this->actingAs($super)->patchJson('/api/church', ['phone' => '0302000000'])->assertStatus(423);
    $this->actingAs($pastor)->postJson('/api/problem-reports', ['message' => 'Everything is locked'])->assertCreated();
    $this->actingAs($pastor)->postJson('/api/problem-reports', ['message' => ''])->assertUnprocessable();
});

it('exports what the list shows, as Excel or CSV, and writes it to the audit trail', function () {
    [, $super, $pastor] = frameChurch();

    $csv = $this->actingAs($pastor)->get('/api/export/staff?format=csv')->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
    $body = $csv->getContent();
    expect($body)->toStartWith("\u{FEFF}Name,")->toContain('District Pastor')->not->toContain('Accra Pastor')
        ->and($csv->headers->get('Content-Disposition'))->toContain('staff-'.now()->format('Y-m-d').'.csv');

    $xlsx = $this->actingAs($super)->get('/api/export/places?format=xlsx')->assertOk()->getContent();
    $file = tempnam(sys_get_temp_dir(), 'zx').'.xlsx';
    file_put_contents($file, $xlsx);
    $zip = new ZipArchive;
    expect($zip->open($file))->toBeTrue();
    $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
    $zip->close();
    unlink($file);
    expect($sheet)->toContain('Tamale District')->toContain('Accra District');

    $this->actingAs($super)->get('/api/export/audit?format=xlsx')->assertOk();
    $this->actingAs($pastor)->getJson('/api/export/audit?format=csv')->assertForbidden();
    $this->actingAs($super)->getJson('/api/export/nothing?format=csv')->assertNotFound();
    $this->actingAs($super)->getJson('/api/export/staff?format=pdf')->assertUnprocessable();
    expect(DB::table('audit_events')->where('action', 'export.made')->count())->toBe(3);
});

it('keeps a spreadsheet cell from running as a formula', function () {
    $csv = Spreadsheet::csv(['Name'], [['=HYPERLINK("http://x")'], ['+1'], ['Plain']]);
    expect($csv)->toContain("'=HYPERLINK")->toContain("'+1")->toContain('Plain');
});

it('signs the support and IT accounts out after a quiet spell, and nobody else', function () {
    [$church, $super] = frameChurch();
    $it = app(StaffService::class)->add($super, 'IT Person', 'it@example.test', 'It-password-12', 'it_admin', $church->headOffice());
    expect(SignOutWhenIdle::limitFor($it))->toBe(15)->and(SignOutWhenIdle::limitFor($super))->toBe(0);

    $this->actingAs($super)->getJson('/api/shell', ['X-Zx-Input-Age' => 99999])->assertOk();

    $this->actingAs($it)->getJson('/api/shell', ['X-Zx-Input-Age' => 60])->assertOk()->assertJsonPath('idle_minutes', 15);
    $this->travel(20)->minutes();
    // The bell's background check says no one has touched the screen: signed out, and written to the trail.
    $this->getJson('/api/notifications', ['X-Zx-Input-Age' => 1260])->assertUnauthorized()->assertJson(['signed_out_idle' => true]);
    expect(DB::table('audit_events')->where('action', 'auth.signed_out_idle')->count())->toBe(1);
});
