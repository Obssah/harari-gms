<?php

use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;

/*
| A signed-in staff member who is refused a page, or asks for a case
| outside their scope, leaves auth.access_denied in the audit chain
| (ASVS V16.3.2; Q210; issue #755). Synthetic staff, offices and cases.
*/

/** A staff member with $role in $office. */
function adqStaff(string $email, string $role, string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-adq';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, 'office', ?, ?, ?)",
        [$user->id, $role, $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$user->id, $office]);

    return $user->refresh();
}

/**
 * The access_denied events of $user, oldest first.
 *
 * @return list<array{data: array<string, mixed>, ip: ?string}>
 */
function adqEvents(StaffUser $user): array
{
    DB::statement('RESET ROLE');
    $rows = DB::select(
        "SELECT data::text AS data, host(source_ip) AS ip FROM audit.events WHERE actor_ref = ? AND action = 'auth.access_denied' ORDER BY id",
        [$user->id],
    );
    DB::statement('SET ROLE gms_staff');

    return array_map(fn (object $row): array => ['data' => json_decode($row->data, true, flags: JSON_THROW_ON_ERROR), 'ip' => $row->ip], $rows);
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Adq');
    $this->approver = $this->staff('Approver Adq');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-ADQ-A', 'Synthetic Office Adq') RETURNING id");
    $other = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-ADQ-B', 'Synthetic Office Adq B') RETURNING id");
    $this->officer = adqStaff('officer.adq@gms.invalid', 'case_officer', $this->office);
    $this->auditor = adqStaff('auditor.adq@gms.invalid', 'auditor', $this->office);
    $this->own = (string) DB::scalar('INSERT INTO cases.cases (reference, lead_office_id) VALUES (?, ?) RETURNING id', ['GMS-2019-755001', $this->office]);
    $this->elsewhere = (string) DB::scalar('INSERT INTO cases.cases (reference, lead_office_id) VALUES (?, ?) RETURNING id', ['GMS-2019-755009', $other]);

    StaffSession::start(session()->driver());
    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('records a case outside the person\'s scope as a 404 they were refused, with the route and staff IP', function () {
    $this->actingAs($this->officer)->get('/cases/'.$this->elsewhere)->assertNotFound();

    expect(adqEvents($this->officer))->toBe([
        ['data' => ['route' => 'filament.staff.pages.case', 'method' => 'GET', 'status' => 404], 'ip' => '127.0.0.1'],
    ]);
});

it('records a page the person\'s role does not open as a 403', function () {
    $this->actingAs($this->auditor)->get('/cases/'.$this->own)->assertForbidden();

    expect(adqEvents($this->auditor))->toBe([
        ['data' => ['route' => 'filament.staff.pages.case', 'method' => 'GET', 'status' => 403], 'ip' => '127.0.0.1'],
    ]);
});

it('records a panel the person has no role for, refused before the page', function () {
    $this->actingAs($this->officer)->get('/admin')->assertForbidden();

    expect(adqEvents($this->officer))->toHaveCount(1)
        ->and(adqEvents($this->officer)[0]['data']['status'])->toBe(403);
});

it('records nothing for a page the person may open, or for someone not signed in', function () {
    $this->actingAs($this->officer)->get('/cases/'.$this->own)->assertOk();
    auth()->logout();
    $this->get('/cases/'.$this->elsewhere)->assertRedirect('/login');

    DB::statement('RESET ROLE');
    expect(DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'auth.access_denied'"))->toBe(0);
});
