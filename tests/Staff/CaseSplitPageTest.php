<?php

use App\Filament\Pages\CasePage;
use App\Models\StaffUser;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C05 case page, part n: splitting a case before it is routed (issue
| #484), over SplitCase (#323, Q122). Fixtures by the test superuser; the
| site itself as gms_staff, so RLS and the rules apply. Synthetic staff,
| offices, categories, cases and texts only.
*/

/** A staff member who can sign in, with one role in force in $office. */
function cslStaff(string $email, string $role, string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-csl';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, 'office', ?, ?, ?)",
        [$user->id, $role, $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$user->id, $office]);

    return $user;
}

/** A case in $state in $office, filed as $mode. */
function cslCase(string $reference, string $office, string $state, string $mode = 'anonymous'): string
{
    $id = test()->case($reference, $office);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update(
        "UPDATE cases.cases SET state = ?, identity_mode = ?, description = 'Synthetic: the road and the water point.', description_language = 'en' WHERE id = ?",
        [$state, $mode, $id],
    );
    DB::select("SELECT set_config('app.in_transition', 'off', true)");

    return $id;
}

/** Reads as the test superuser, then goes back to gms_staff. */
function cslAsOwner(Closure $read): mixed
{
    DB::statement('RESET ROLE');
    try {
        return $read();
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/** @return list<string> the keys of the categories of the cases split off $caseId, in order */
function cslParts(string $caseId): array
{
    return cslAsOwner(fn () => array_column(DB::select(
        'SELECT k.key FROM cases.case_links l JOIN cases.cases c ON c.id = l.case_id JOIN config.categories k ON k.id = c.category_id
         WHERE l.linked_case_id = ? AND l.kind = \'split_from\' ORDER BY c.reference',
        [$caseId],
    ), 'key'));
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Csl');
    $this->approver = $this->staff('Approver Csl');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CSL-A', 'Synthetic Office Csl') RETURNING id");
    $this->officer = cslStaff('officer.csl@gms.invalid', 'triage_officer', $this->office);
    $this->supervisor = cslStaff('supervisor.csl@gms.invalid', 'supervisor', $this->office);

    $parent = (string) DB::scalar("INSERT INTO config.categories (key, name) VALUES ('csl_services', 'Synthetic services Csl') RETURNING id");
    $this->water = (string) DB::scalar("INSERT INTO config.categories (key, name, parent_id, sort_order) VALUES ('csl_water', 'Synthetic water Csl', ?, 1) RETURNING id", [$parent]);
    $this->roads = (string) DB::scalar("INSERT INTO config.categories (key, name, parent_id, sort_order) VALUES ('csl_roads', 'Synthetic roads Csl', ?, 2) RETURNING id", [$parent]);
    $this->closed = (string) DB::scalar("INSERT INTO config.categories (key, name, parent_id, active) VALUES ('csl_closed', 'Synthetic closed Csl', ?, false) RETURNING id", [$parent]);
    $this->parent = $parent;

    $this->case = cslCase('GMS-2019-484001', $this->office, 'triage');

    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('offers splitting to a supervisor, before the case is routed', function () {
    $this->actingAs($this->officer);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionHidden('split_case');

    $this->actingAs($this->supervisor);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionVisible('split_case');

    DB::statement('RESET ROLE');
    $registered = cslCase('GMS-2019-484002', $this->office, 'registered');
    $assigned = cslCase('GMS-2019-484003', $this->office, 'assigned');
    DB::statement('SET ROLE gms_staff');
    Livewire::test(CasePage::class, ['case' => $registered])
        ->assertActionVisible('split_case');
    Livewire::test(CasePage::class, ['case' => $assigned])
        ->assertActionHidden('split_case');
});

it('splits the case into one new case per category picked, from the active leaves only', function () {
    $this->actingAs($this->supervisor);
    $try = fn (array $data) => Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('split_case', data: [...['categories' => [$this->roads, $this->water], 'reason' => 'Synthetic: two separate issues.'], ...$data]);

    $try(['categories' => []])->assertHasActionErrors(['categories' => 'required']);
    $try(['reason' => ''])->assertHasActionErrors(['reason' => 'required']);
    $try(['reason' => str_repeat('a', 1001)])->assertHasActionErrors(['reason' => 'max']);
    $try(['categories' => [$this->closed]])->assertHasActionErrors(['categories.0' => 'in']);
    $try(['categories' => [$this->parent]])->assertHasActionErrors(['categories.0' => 'in']);
    expect(cslParts($this->case))->toBe([]);

    $try([])->assertHasNoActionErrors()->assertNotified('Saved');

    // The new cases have no lead office yet: region-wide triage staff see them, an office's supervisor once they are routed.
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSee('No case is linked to this one.');

    expect(cslParts($this->case))->toBe(['csl_roads', 'csl_water'])
        ->and(cslAsOwner(fn () => DB::scalar("SELECT reason FROM cases.case_links WHERE linked_case_id = ? AND kind = 'split_from' LIMIT 1", [$this->case])))
        ->toBe('Synthetic: two separate issues.')
        ->and(cslAsOwner(fn () => DB::scalar('SELECT state FROM cases.cases WHERE id = ?', [$this->case])))->toBe('triage');
});

it('refuses to split a confidential filing', function () {
    DB::statement('RESET ROLE');
    $confidential = cslCase('GMS-2019-484004', $this->office, 'triage', 'confidential');
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->supervisor);

    Livewire::test(CasePage::class, ['case' => $confidential])
        ->callAction('split_case', data: ['categories' => [$this->water], 'reason' => 'Synthetic: two separate issues.'])
        ->assertNotified('Not changed');

    expect(cslParts($confidential))->toBe([]);
});
