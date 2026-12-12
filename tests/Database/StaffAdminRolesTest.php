<?php

use Illuminate\Support\Facades\DB;

/*
| Who opens the admin panel (issue #412; staff-console-map.md §7):
| access.staff_admin_roles(). Fixtures by the test superuser; the check
| as gms_staff with the person's own app.staff_id. Synthetic people only.
*/

/** A staff member with the given regional or locale roles. */
function sadmStaff(string $name, array $roles, ?string $validTo = null): string
{
    $id = test()->staff($name);
    foreach ($roles as $role) {
        $locale = in_array($role, ['translator', 'language_reviewer'], true);
        DB::insert(
            'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_locale, granted_by, approved_by, valid_from, valid_to) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$id, $role, $locale ? 'locale' : 'region', $locale ? 'am' : null, test()->granter, test()->approver,
                $validTo === null ? now()->subDay() : now()->subDays(10), $validTo],
        );
    }

    return $id;
}

/** @return list<string> */
function sadmRoles(?string $staffId): array
{
    return test()->asRole('gms_staff', $staffId, fn () => array_map(
        fn (object $r): string => $r->role,
        DB::select('SELECT unnest(access.staff_admin_roles()) AS role'),
    ));
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Sadm');
    $this->approver = $this->staff('Approver Sadm');
});

it('marks the eight roles the admin panel serves, and no case role', function () {
    expect(array_map(fn (object $r): string => $r->role, DB::select('SELECT role FROM access.role_catalogue WHERE admin_panel ORDER BY role')))->toBe([
        'administrator', 'auditor', 'content_owner', 'dpo', 'grievance_office_head', 'language_reviewer', 'shutdown_deputy', 'translator',
    ]);
});

it('lists a person\'s admin-panel roles in force, sorted, and leaves out case roles', function () {
    $mixed = sadmStaff('Mixed Sadm', ['translator', 'case_officer', 'auditor', 'administrator', 'dpo']);
    $owner = sadmStaff('Owner Sadm', ['content_owner']);
    $head = sadmStaff('Head Sadm', ['grievance_office_head', 'shutdown_deputy', 'language_reviewer']);
    $officer = sadmStaff('Officer Sadm', ['case_officer', 'supervisor', 'president_office_viewer']);

    expect(sadmRoles($mixed))->toBe(['administrator', 'auditor', 'dpo', 'translator'])
        ->and(sadmRoles($owner))->toBe(['content_owner'])
        ->and(sadmRoles($head))->toBe(['grievance_office_head', 'language_reviewer', 'shutdown_deputy'])
        ->and(sadmRoles($officer))->toBe([])
        ->and(sadmRoles(null))->toBe([])
        ->and($this->asRole('gms_staff', $officer, fn () => DB::scalar("SELECT access.staff_admin_roles() = '{}'::text[]")))->toBeTrue();
});

it('drops a role that has ended or not begun, and every role of an account that is not active', function () {
    $ended = sadmStaff('Ended Sadm', ['administrator'], now()->subDay()->toDateTimeString());
    $later = $this->staff('Later Sadm');
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by, valid_from) VALUES (?, 'auditor', 'region', ?, ?, ?)",
        [$later, $this->granter, $this->approver, now()->addDay()],
    );
    $disabled = sadmStaff('Disabled Sadm', ['administrator', 'auditor']);
    DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = now() WHERE id = ?", [$disabled]);

    expect(sadmRoles($ended))->toBe([])
        ->and(sadmRoles($later))->toBe([])
        ->and(sadmRoles($disabled))->toBe([]);
});

it('runs for staff only, with its owner\'s rights so it does not depend on what staff may read', function () {
    $admin = sadmStaff('Admin Sadm', ['administrator']);

    expect($this->isDenied(fn () => $this->asRole('gms_citizen', null, fn () => DB::select('SELECT access.staff_admin_roles()'))))->toBeTrue()
        ->and($this->isDenied(fn () => $this->asRole('gms_worker', $admin, fn () => DB::select('SELECT access.staff_admin_roles()'))))->toBeTrue()
        ->and(DB::scalar("SELECT has_function_privilege('public', 'access.staff_admin_roles()', 'EXECUTE')"))->toBeFalse()
        ->and(DB::scalar("SELECT prosecdef FROM pg_proc WHERE oid = 'access.staff_admin_roles()'::regprocedure"))->toBeTrue();
});
