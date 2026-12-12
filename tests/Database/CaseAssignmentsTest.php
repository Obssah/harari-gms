<?php

use App\Actions\Cases\DecideAppeal;
use App\Actions\Cases\TransitionCase;
use App\Domain\Cases\AppealDecision;
use App\Domain\Cases\CaseAction;
use App\Domain\Cases\ClosureReason;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Case assignments (issue #164; data-model.md §3.1): kept by triggers on
| cases.cases at T3, T5, T6 and T17. Synthetic cases only.
*/

const CAS_OFFICE_A = '00000000-0000-7000-8000-0000000006a1';
const CAS_OFFICE_B = '00000000-0000-7000-8000-0000000006b1';
const CAS_OFFICE_C = '00000000-0000-7000-8000-0000000006c1';

/** A staff member with one role, scoped to the region, or to one office. */
function casStaff(string $name, string $role, ?string $office = null): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $role, $office === null ? 'region' : 'office', $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, $office]);

    return StaffUser::query()->findOrFail($id);
}

function casAct(StaffUser $user, CaseAction $action, string $role, ?string $office = null, ?string $reason = null, ?ClosureReason $closure = null): string
{
    return (new TransitionCase)->handle($user, test()->case, $action, $role, $reason, $closure, $office);
}

/** @param array<string, string|null> $columns */
function casForce(array $columns): void
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update(
        'UPDATE cases.cases SET '.implode(', ', array_map(fn (string $c): string => "{$c} = ?", array_keys($columns))).' WHERE id = ?',
        [...array_values($columns), test()->case],
    );
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
}

/** @return list<object{office_id: string, officer_id: ?string, accepted: bool, ended: bool}> */
function casRows(): array
{
    return DB::select(
        'SELECT office_id, officer_id, accepted_at IS NOT NULL AS accepted, ended_at IS NOT NULL AS ended
         FROM cases.assignments WHERE case_id = ? ORDER BY assigned_at, id',
        [test()->case],
    );
}

function casRow(string $office, ?string $officer = null, bool $ended = false): object
{
    return (object) ['office_id' => $office, 'officer_id' => $officer, 'accepted' => $officer !== null, 'ended' => $ended];
}

/** The open assignment's id. */
function casOpen(): string
{
    return (string) DB::scalar('SELECT id FROM cases.assignments WHERE case_id = ? AND ended_at IS NULL', [test()->case]);
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Cas');
    $this->approver = $this->staff('Approver Cas');
    $this->triage = casStaff('Triage Cas', 'triage_officer');
    $this->officer = casStaff('Officer Cas', 'case_officer');
    $this->supervisor = casStaff('Supervisor Cas', 'supervisor');
    $this->case = $this->case('GMS-2019-000640', null);
});

it('opens an assignment for the office at T3 and records the officer who accepts it at T5', function () {
    casAct($this->triage, CaseAction::StartTriage, 'triage_officer');
    expect(casRows())->toBe([]);

    casAct($this->triage, CaseAction::RouteCase, 'triage_officer', CAS_OFFICE_A);
    expect(casRows())->toEqual([casRow(CAS_OFFICE_A)]);

    casAct($this->officer, CaseAction::AcceptCase, 'case_officer');
    expect(casRows())->toEqual([casRow(CAS_OFFICE_A, $this->officer->id)])
        ->and(DB::scalar('SELECT accepted_at >= assigned_at FROM cases.assignments WHERE case_id = ?', [$this->case]))->toBeTrue();
});

it('ends the assignment at each transfer (T6), whether accepted or not', function () {
    casForce(['state' => 'triage']);
    casAct($this->triage, CaseAction::RouteCase, 'triage_officer', CAS_OFFICE_A);
    casAct($this->officer, CaseAction::AcceptCase, 'case_officer');
    casAct($this->officer, CaseAction::TransferCase, 'case_officer', CAS_OFFICE_B, 'other_office_mandate');
    casAct($this->supervisor, CaseAction::TransferCase, 'supervisor', CAS_OFFICE_C, 'wrong_woreda');
    casAct($this->officer, CaseAction::AcceptCase, 'case_officer');

    expect(casRows())->toEqual([
        casRow(CAS_OFFICE_A, $this->officer->id, ended: true),
        casRow(CAS_OFFICE_B, ended: true),
        casRow(CAS_OFFICE_C, $this->officer->id),
    ])->and(DB::scalar(
        'SELECT bool_and(a.ended_at = b.assigned_at) FROM cases.assignments a JOIN cases.assignments b ON b.case_id = a.case_id AND b.assigned_at > a.assigned_at
         WHERE a.case_id = ? AND NOT EXISTS (SELECT 1 FROM cases.assignments m WHERE m.case_id = a.case_id AND m.assigned_at > a.assigned_at AND m.assigned_at < b.assigned_at)',
        [$this->case],
    ))->toBeTrue();
});

it('opens a new assignment when an upheld appeal sends the case back (T17), even to the same office', function () {
    $appellate = casStaff('Appellate Cas', 'appellate_officer');
    casForce(['state' => 'triage']);
    casAct($this->triage, CaseAction::RouteCase, 'triage_officer', CAS_OFFICE_A);
    casAct($this->officer, CaseAction::AcceptCase, 'case_officer');
    casForce(['state' => 'appeal']);
    DB::insert("INSERT INTO cases.appeals (case_id, grounds_code, appellate_officer_id) VALUES (?, 'unfair', ?)", [$this->case, $appellate->id]);
    expect(casRows())->toEqual([casRow(CAS_OFFICE_A, $this->officer->id)]);

    $this->stepUp($appellate->id, 'case.uphold_appeal', $this->case);
    (new DecideAppeal)->handle($appellate, $this->case, AppealDecision::Upheld, 'new_facts', officeId: CAS_OFFICE_A);

    expect(casRows())->toEqual([casRow(CAS_OFFICE_A, $this->officer->id, ended: true), casRow(CAS_OFFICE_A)]);
});

it('keeps the last assignment through closure, so a reopened case goes back to its officer (Q57)', function () {
    casForce(['state' => 'triage']);
    casAct($this->triage, CaseAction::RouteCase, 'triage_officer', CAS_OFFICE_A);
    casAct($this->officer, CaseAction::AcceptCase, 'case_officer');
    $open = casOpen();
    casForce(['state' => 'closed', 'closure_reason' => 'resolved', 'closed_at' => now()->toIso8601String()]);
    expect(casOpen())->toBe($open);

    StaffContext::run($this->supervisor->id, fn () => DB::select("SELECT access.record_step_up('case.reopen_case', ?::uuid)", [$this->case]));
    casAct($this->supervisor, CaseAction::ReopenCase, 'supervisor', reason: 'decision_error');

    expect(casOpen())->toBe($open)
        ->and(casRows())->toEqual([casRow(CAS_OFFICE_A, $this->officer->id)]);
});

it('leaves an assignment nobody accepted unaccepted when the case is reopened', function () {
    casForce(['state' => 'triage']);
    casAct($this->triage, CaseAction::RouteCase, 'triage_officer', CAS_OFFICE_A);
    casForce(['state' => 'closed', 'closure_reason' => 'redirected', 'closed_at' => now()->toIso8601String()]);

    StaffContext::run($this->supervisor->id, fn () => DB::select("SELECT access.record_step_up('case.reopen_case', ?::uuid)", [$this->case]));
    casAct($this->supervisor, CaseAction::ReopenCase, 'supervisor', reason: 'decision_error');

    expect(casRows())->toEqual([casRow(CAS_OFFICE_A)]);
});

it('records no officer when no staff member is signed in, and acts only on entering assigned', function () {
    casForce(['state' => 'assigned']);
    expect(casRows())->toBe([]);

    casForce(['state' => 'triage']);
    casForce(['state' => 'assigned', 'lead_office_id' => CAS_OFFICE_A]);
    casForce(['state' => 'investigation']);
    expect(casRows())->toEqual([casRow(CAS_OFFICE_A)]);

    casForce(['state' => 'assigned']);
    casForce(['state' => 'assigned']);
    expect(casRows())->toEqual([casRow(CAS_OFFICE_A, ended: true), casRow(CAS_OFFICE_A)]);

    casForce(['lead_office_id' => CAS_OFFICE_B]);
    casForce(['state' => 'investigation', 'lead_office_id' => CAS_OFFICE_C]);
    expect(casRows())->toEqual([casRow(CAS_OFFICE_A, ended: true), casRow(CAS_OFFICE_A, ended: true), casRow(CAS_OFFICE_B)]);
});

it('accepts only the open assignment, once', function () {
    casForce(['state' => 'assigned', 'lead_office_id' => CAS_OFFICE_A]);
    StaffContext::run($this->officer->id, fn () => casForce(['state' => 'investigation']));
    StaffContext::run($this->supervisor->id, function () {
        casForce(['state' => 'assigned']);
        casForce(['state' => 'investigation']);
        casForce(['state' => 'assigned']);
        casForce(['state' => 'investigation']);
    });

    expect(casRows())->toEqual([
        casRow(CAS_OFFICE_A, $this->officer->id, ended: true),
        casRow(CAS_OFFICE_A, $this->supervisor->id, ended: true),
        casRow(CAS_OFFICE_A, $this->supervisor->id),
    ]);
});

it('never deletes an assignment and changes it only to accept it once and end it once', function () {
    casForce(['state' => 'assigned', 'lead_office_id' => CAS_OFFICE_A]);
    $open = casOpen();
    $refused = function (string $sql, array $bindings = []): string {
        try {
            DB::transaction(fn () => DB::statement($sql, $bindings));

            return 'changed';
        } catch (QueryException $e) {
            return $e->getCode();
        }
    };

    expect($refused('DELETE FROM cases.assignments WHERE id = ?', [$open]))->toBe('55000')
        ->and($refused('UPDATE cases.assignments SET office_id = ? WHERE id = ?', [CAS_OFFICE_B, $open]))->toBe('55000')
        ->and($refused('UPDATE cases.assignments SET assigned_at = assigned_at - interval \'1 day\' WHERE id = ?', [$open]))->toBe('55000')
        ->and($refused('UPDATE cases.assignments SET officer_id = ? WHERE id = ?', [$this->officer->id, $open]))->toBe('23514')
        ->and($refused('UPDATE cases.assignments SET ended_at = assigned_at - interval \'1 second\' WHERE id = ?', [$open]))->toBe('23514')
        ->and($refused('UPDATE cases.assignments SET officer_id = ?, accepted_at = assigned_at - interval \'1 second\' WHERE id = ?', [$this->officer->id, $open]))->toBe('23514')
        ->and($refused('INSERT INTO cases.assignments (case_id, office_id) VALUES (?, ?)', [$this->case, CAS_OFFICE_B]))->toBe('23505');

    DB::update('UPDATE cases.assignments SET officer_id = ?, accepted_at = clock_timestamp() WHERE id = ?', [$this->officer->id, $open]);
    expect($refused('UPDATE cases.assignments SET officer_id = ?, accepted_at = clock_timestamp() WHERE id = ?', [$this->supervisor->id, $open]))->toBe('55000')
        ->and($refused('UPDATE cases.assignments SET accepted_at = accepted_at + interval \'1 second\' WHERE id = ?', [$open]))->toBe('55000')
        ->and($refused('UPDATE cases.assignments SET accepted_at = assigned_at - interval \'1 second\' WHERE id = ?', [$open]))->toBe('55000');

    DB::update('UPDATE cases.assignments SET ended_at = clock_timestamp() WHERE id = ?', [$open]);
    expect($refused('UPDATE cases.assignments SET ended_at = clock_timestamp() WHERE id = ?', [$open]))->toBe('55000');
});

it('shows staff the assignments of the cases they see, and lets no role write them', function () {
    casForce(['state' => 'assigned', 'lead_office_id' => CAS_OFFICE_A]);
    $inA = casStaff('Officer A Cas', 'case_officer', CAS_OFFICE_A);
    $inB = casStaff('Officer B Cas', 'case_officer', CAS_OFFICE_B);
    $count = fn (StaffUser $user) => $this->asRole('gms_staff', $user->id, fn () => DB::scalar('SELECT count(*) FROM cases.assignments'));

    expect($count($inA))->toBe(1)->and($count($inB))->toBe(0);

    foreach (['gms_staff', 'gms_citizen', 'gms_worker', 'gms_audit', 'gms_report'] as $role) {
        expect(DB::scalar("SELECT has_table_privilege(?, 'cases.assignments', 'INSERT, UPDATE, DELETE')", [$role]))->toBeFalse();
    }
    expect(DB::scalar("SELECT has_table_privilege('gms_citizen', 'cases.assignments', 'SELECT')"))->toBeFalse();
});
