<?php

use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;

/*
| Architecture.md §11 test 6 (issue #633): a staff request from an
| address outside the allowed ranges gets 403 from RestrictStaffNetwork,
| even with a valid session. The guard runs before the session is read,
| so a signed-in officer who leaves the staff network is refused every
| page, and the page records nothing (no case.viewed). Back inside the
| ranges, the same session works again: it was valid all along.
|
| Addresses are from the documentation ranges (RFC 5737) and the VPN
| subnet of the examples; synthetic staff, offices and cases only.
*/

const SNW_STAFF_VPN = '10.8.0.0/24';
const SNW_INSIDE = '10.8.0.5';
const SNW_OUTSIDE = '203.0.113.11';

/** A staff member who can sign in, with $role in force in $office. */
function snwStaff(string $email, string $role, ?string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-snw';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$user->id, $role, $office === null ? 'region' : 'office', $office, test()->granter, test()->approver],
    );
    if ($office !== null) {
        DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$user->id, $office]);
    }

    return $user->refresh();
}

/** How many times $case was recorded as viewed. */
function snwViews(string $case): int
{
    DB::statement('RESET ROLE');
    try {
        return (int) DB::scalar("SELECT count(*) FROM audit.events WHERE case_id = ? AND action = 'case.viewed'", [$case]);
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/**
 * Every GET page of the staff site's two panels, as paths, with each
 * parameter filled with $case.
 *
 * @return list<string>
 */
function snwPanelPages(string $case): array
{
    $paths = [];
    /** @var Route $route */
    foreach (app('router')->getRoutes() as $route) {
        $name = (string) $route->getName();
        if (in_array('GET', $route->methods(), true) && (str_starts_with($name, 'filament.staff.') || str_starts_with($name, 'filament.admin.'))) {
            $paths[] = '/'.ltrim((string) preg_replace('/\{[^}]+\}/', $case, $route->uri()), '/');
        }
    }

    return array_values(array_unique($paths));
}

beforeEach(function () {
    config(['gms.staff_networks' => [SNW_STAFF_VPN]]);
    $this->granter = $this->staff('Granter Snw');
    $this->approver = $this->staff('Approver Snw');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-SNW-A', 'Synthetic Office Snw') RETURNING id");
    $this->officer = snwStaff('officer.snw@gms.invalid', 'case_officer', $this->office);
    $this->admin = snwStaff('admin.snw@gms.invalid', 'administrator', null);
    $this->case = $this->case('GMS-2019-633001', $this->office);
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('refuses a signed-in officer outside the ranges, records no view, and lets the same session in again inside', function () {
    StaffSession::start(session()->driver());
    $this->actingAs($this->officer)->withCookie((string) config('session.cookie'), (string) session()->getId());

    $this->withServerVariables(['REMOTE_ADDR' => SNW_INSIDE])->get('/cases/'.$this->case)
        ->assertOk()->assertSee('GMS-2019-633001');
    expect(snwViews($this->case))->toBe(1);

    $refused = $this->withServerVariables(['REMOTE_ADDR' => SNW_OUTSIDE])->get('/cases/'.$this->case)->assertForbidden();
    expect($refused->getContent())->not->toContain('GMS-2019-633001')->not->toContain(SNW_OUTSIDE)
        ->and(snwViews($this->case))->toBe(1);

    $this->withServerVariables(['REMOTE_ADDR' => SNW_OUTSIDE])->get('/my-work')->assertForbidden();
    $this->withServerVariables(['REMOTE_ADDR' => SNW_OUTSIDE])->postJson('/livewire/update', ['components' => []])->assertForbidden();

    // The session was valid throughout: back inside, it opens the page.
    $this->withServerVariables(['REMOTE_ADDR' => SNW_INSIDE])->get('/cases/'.$this->case)
        ->assertOk()->assertSee('GMS-2019-633001');
    expect(snwViews($this->case))->toBe(2);
});

it('refuses every page of both panels to a signed-in staff member outside the ranges', function () {
    $pages = snwPanelPages($this->case);
    expect($pages)->toContain('/my-work', '/cases/'.$this->case, '/admin')
        ->and(count($pages))->toBeGreaterThan(40);

    $let = [];
    foreach ([$this->officer, $this->admin] as $user) {
        StaffSession::start(session()->driver());
        // As a browser sends it: the session cookie on every request.
        $this->actingAs($user)->withCookie((string) config('session.cookie'), (string) session()->getId());
        foreach ($pages as $path) {
            $status = $this->withServerVariables(['REMOTE_ADDR' => SNW_OUTSIDE])->get($path)->getStatusCode();
            if ($status !== 403) {
                $let[] = "{$user->email} {$path} {$status}";
            }
        }
    }

    expect($let)->toBe([]);

    // Inside the ranges, the same sessions reach their own panel.
    $this->actingAs($this->admin)->withServerVariables(['REMOTE_ADDR' => SNW_INSIDE])->get('/admin')->assertOk();
});
