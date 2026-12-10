<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Row-level security for staff on cases.cases (data-model.md §5.2;
| domain-model.md §5; threat model AS1). Synthetic data only.
*/

const RLS_OFFICE_A = '00000000-0000-7000-8000-00000000000a';
const RLS_OFFICE_B = '00000000-0000-7000-8000-00000000000b';

beforeEach(function () {
    $this->granter = $this->staff('Granter One');
    $this->approver = $this->staff('Approver Two');

    $this->caseA = $this->case('GMS-2019-000001', RLS_OFFICE_A);
    $this->caseB = $this->case('GMS-2019-000002', RLS_OFFICE_B);
    $this->caseSenior = $this->case('GMS-2019-000003', RLS_OFFICE_A, 'senior_official');
});

function rlsScope(string $staffId, ?string $officeId): void
{
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$staffId, $officeId]);
}

function rlsExclude(string $caseId, string $staffId, string $source = 'reported_official'): void
{
    DB::insert('INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, ?)', [$caseId, $staffId, $source]);
}

it('shows staff no case at all without app.staff_id', function () {
    expect($this->visibleTo(null))->toBe([]);
});

it('treats an empty app.staff_id like none, without an error', function () {
    // A GUC set with SET LOCAL in an earlier transaction reads back as ''.
    expect($this->visibleTo(''))->toBe([]);
});

it('shows a staff member nothing without a scope', function () {
    expect($this->visibleTo($this->staff('No Scope')))->toBe([]);
});

it('shows an office scope only the cases of that office, not senior-official ones', function () {
    $officer = $this->staff('Office A Officer');
    rlsScope($officer, RLS_OFFICE_A);

    expect($this->visibleTo($officer))->toBe(['GMS-2019-000001']);
});

it('shows a regional scope every case except senior-official ones', function () {
    $regional = $this->staff('Regional Officer');
    rlsScope($regional, null);

    expect($this->visibleTo($regional))->toBe(['GMS-2019-000001', 'GMS-2019-000002']);
});

it('hides a case from an excluded person, even with a regional scope', function (string $source) {
    $regional = $this->staff('Regional But Named');
    rlsScope($regional, null);
    rlsExclude($this->caseA, $regional, $source);

    expect($this->visibleTo($regional))->toBe(['GMS-2019-000002']);
})->with(['reported_official', 'line_manager', 'declaration', 'manual']);

it('shows senior-official cases only through a valid independent-queue assignment', function () {
    $independent = $this->staff('Independent Unit');
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, 'independent_reviewer', 'independent_queue', ?, ?)",
        [$independent, $this->granter, $this->approver],
    );

    expect($this->visibleTo($independent))->toBe(['GMS-2019-000003']);
});

it('stops showing senior-official cases when the assignment has expired or not started', function (string $from, string $to) {
    $independent = $this->staff('Former Independent');
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by, valid_from, valid_to) VALUES (?, 'independent_reviewer', 'independent_queue', ?, ?, now() + ?::interval, now() + ?::interval)",
        [$independent, $this->granter, $this->approver, $from, $to],
    );

    expect($this->visibleTo($independent))->toBe([]);
})->with([
    'expired' => ['-30 days', '-1 day'],
    'not started' => ['+1 day', '+30 days'],
]);

it('hides a senior-official case from an excluded independent reviewer', function () {
    $independent = $this->staff('Independent But Named');
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, 'independent_reviewer', 'independent_queue', ?, ?)",
        [$independent, $this->granter, $this->approver],
    );
    rlsExclude($this->caseSenior, $independent);

    expect($this->visibleTo($independent))->toBe([]);
});

it('cannot be widened by a staff member setting another app.staff_id', function () {
    // The staff site sets app.staff_id from the authenticated session; a raw
    // query cannot read more than the id it names, and cannot change RLS.
    $officer = $this->staff('Office B Officer');
    rlsScope($officer, RLS_OFFICE_B);

    expect($this->asRole('gms_staff', $officer, function () {
        return $this->isDenied(fn () => DB::statement('ALTER TABLE cases.cases DISABLE ROW LEVEL SECURITY'));
    }))->toBeTrue();
});

it('rejects a joiner whose approver is the granter', function () {
    $joiner = $this->staff('New Joiner');

    expect(fn () => DB::transaction(fn () => DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, 'officer', 'region', ?, ?)",
        [$joiner, $this->granter, $this->granter],
    )))->toThrow(QueryException::class, 'role_assignments_approver_not_granter');
});
