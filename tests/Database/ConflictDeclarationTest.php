<?php

use App\Actions\Cases\ClearConflict;
use App\Actions\Cases\DeclareConflict;
use App\Actions\Cases\ListConflictDeclarations;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Models\StaffUser;
use App\Support\Auth\StepUpRequired;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Conflict-of-interest declarations on a case (issue #218;
| domain-model.md §5 rule 5; staff-console-map.md C11; Q77).
| Synthetic staff and cases only.
*/

const CFD_OFFICE = '00000000-0000-7000-8000-000000000ee1';

/** A member of staff with $role, scoped to the region, or to an office the case is not in. */
function cfdStaff(string $name, string $role, bool $region = true): StaffUser
{
    $id = test()->staff($name);
    $office = $region ? null : '00000000-0000-7000-8000-000000000ee2';
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $role, $region ? 'region' : 'office', $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, $office]);

    return StaffUser::query()->findOrFail($id);
}

function cfdDeclare(StaffUser $user, string $reason = 'The complainant is my cousin.', ?string $case = null): string
{
    return app(DeclareConflict::class)->handle($user, $case ?? test()->case, $reason, '192.0.2.81');
}

function cfdStepUp(StaffUser $user, ?string $case = null): void
{
    StaffContext::run($user->id, fn () => DB::select("SELECT access.record_step_up('conflict.clear', ?::uuid)", [$case ?? test()->case]));
}

function cfdClear(StaffUser $user, string $declaration, string $reason = 'Checked with the declarer: a distant relation only.'): void
{
    app(ClearConflict::class)->handle($user, $declaration, $reason, '192.0.2.82');
}

/** The error of a statement run in its own savepoint, so the test's transaction goes on; '' if none. */
function cfdError(Closure $statement): string
{
    try {
        DB::transaction($statement);

        return '';
    } catch (QueryException $e) {
        return $e->getMessage();
    }
}

/** Whether $user sees the case, under the staff role and its row security. */
function cfdSees(StaffUser $user, ?string $case = null): bool
{
    return test()->asRole('gms_staff', $user->id, fn () => DB::scalar('SELECT count(*) FROM cases.cases WHERE id = ?', [$case ?? test()->case])) === 1;
}

/**
 * @return list<array<string, mixed>>
 */
function cfdList(StaffUser $user, ?string $case = null, bool $openOnly = false): array
{
    return test()->asRole('gms_staff', $user->id, fn () => app(ListConflictDeclarations::class)->handle($user, $case, $openOnly));
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Cfd');
    $this->approver = $this->staff('Approver Cfd');
    $this->case = $this->case('HR-2026-CFD01', CFD_OFFICE);
    $this->officer = cfdStaff('Officer Cfd', 'case_officer');
    $this->supervisor = cfdStaff('Supervisor Cfd', 'supervisor');
});

it('lets anyone who sees the case declare, and hides the case from them at once', function () {
    expect(cfdSees($this->officer))->toBeTrue();

    $id = cfdDeclare($this->officer, "  The complainant is my cousin.\n");
    $row = DB::selectOne('SELECT case_id, staff_id, reason, cleared_at FROM cases.conflict_declarations WHERE id = ?', [$id]);
    $audit = DB::selectOne("SELECT actor_kind, actor_ref, actor_role, case_id, subject, data, host(source_ip) AS ip FROM audit.events WHERE action = 'conflict.declared'");

    expect($row)->toEqual((object) ['case_id' => $this->case, 'staff_id' => $this->officer->id, 'reason' => 'The complainant is my cousin.', 'cleared_at' => null])
        ->and(DB::select('SELECT source FROM cases.case_exclusions WHERE case_id = ? AND staff_id = ?', [$this->case, $this->officer->id]))
        ->toEqual([(object) ['source' => 'declaration']])
        ->and($audit)->toEqual((object) [
            'actor_kind' => 'staff', 'actor_ref' => $this->officer->id, 'actor_role' => null, 'case_id' => $this->case,
            'subject' => 'cases.conflict_declarations:'.$id, 'data' => '{}', 'ip' => '192.0.2.81',
        ])
        ->and(cfdSees($this->officer))->toBeFalse()
        ->and(fn () => cfdDeclare($this->officer))->toThrow(CaseNotFound::class)
        ->and(cfdSees($this->supervisor))->toBeTrue();
});

it('refuses a declaration on a case the person cannot see, or without a reason', function () {
    $elsewhere = cfdStaff('Elsewhere Officer Cfd', 'case_officer', region: false);
    $excluded = cfdStaff('Excluded Officer Cfd', 'case_officer');
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $excluded->id]);

    expect(fn () => cfdDeclare($elsewhere))->toThrow(CaseNotFound::class)
        ->and(fn () => cfdDeclare($excluded))->toThrow(CaseNotFound::class)
        ->and(fn () => cfdDeclare($this->officer, case: '00000000-0000-7000-8000-000000000999'))->toThrow(CaseNotFound::class)
        ->and(fn () => cfdDeclare($this->officer, " \t\n"))->toThrow(InvalidArgumentException::class)
        ->and(fn () => cfdDeclare($this->officer, str_repeat('x', 1001)))->toThrow(InvalidArgumentException::class)
        ->and(cfdDeclare($this->officer, str_repeat('x', 1000)))->toBeString()
        ->and(fn () => $this->asRole('gms_staff', null, fn () => DB::scalar('SELECT cases.declare_conflict(?::uuid, ?, NULL)', [$this->case, 'A reason.'])))
        ->toThrow(QueryException::class, 'no such case');
});

it('lets a supervisor clear a declaration with a reason and a step-up, so the declarer sees the case again', function () {
    $id = cfdDeclare($this->officer);

    expect(fn () => cfdClear($this->supervisor, $id))->toThrow(StepUpRequired::class);

    cfdStepUp($this->supervisor);
    cfdClear($this->supervisor, $id, "  Checked: a distant relation only.\n");

    expect(DB::selectOne('SELECT cleared_by, clear_reason, cleared_at IS NOT NULL AS cleared FROM cases.conflict_declarations WHERE id = ?', [$id]))
        ->toEqual((object) ['cleared_by' => $this->supervisor->id, 'clear_reason' => 'Checked: a distant relation only.', 'cleared' => true])
        ->and(DB::scalar('SELECT count(*) FROM cases.case_exclusions WHERE case_id = ?', [$this->case]))->toBe(0)
        ->and(cfdSees($this->officer))->toBeTrue()
        ->and(DB::scalar('SELECT count(*) FROM access.step_up_grants WHERE staff_user_id = ? AND used_at IS NOT NULL', [$this->supervisor->id]))->toBe(1)
        ->and(DB::selectOne("SELECT actor_ref, actor_role, case_id, subject, data, host(source_ip) AS ip FROM audit.events WHERE action = 'conflict.cleared'"))
        ->toEqual((object) [
            'actor_ref' => $this->supervisor->id, 'actor_role' => 'supervisor', 'case_id' => $this->case,
            'subject' => 'cases.conflict_declarations:'.$id, 'data' => '{}', 'ip' => '192.0.2.82',
        ]);

    // A new conflict may be declared once the old one is cleared.
    expect(cfdDeclare($this->officer))->not->toBe($id);
});

it('lets only a supervisor who sees the case clear it, once, with a reason', function () {
    $id = cfdDeclare($this->officer);
    $head = cfdStaff('Office Head Cfd', 'office_head');
    $elsewhere = cfdStaff('Elsewhere Supervisor Cfd', 'supervisor', region: false);
    $excluded = cfdStaff('Excluded Supervisor Cfd', 'supervisor');
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $excluded->id]);
    foreach ([$head, $elsewhere, $excluded, $this->supervisor] as $person) {
        cfdStepUp($person);
    }

    expect(fn () => cfdClear($head, $id))->toThrow(TransitionRefused::class)
        ->and(fn () => cfdClear($elsewhere, $id))->toThrow(CaseNotFound::class)
        ->and(fn () => cfdClear($excluded, $id))->toThrow(CaseNotFound::class)
        ->and(fn () => cfdClear($this->supervisor, '00000000-0000-7000-8000-000000000999'))->toThrow(CaseNotFound::class)
        ->and(fn () => cfdClear($this->supervisor, $id, " \n"))->toThrow(InvalidArgumentException::class)
        ->and(fn () => cfdClear($this->supervisor, $id, str_repeat('x', 1001)))->toThrow(InvalidArgumentException::class)
        ->and(DB::scalar('SELECT count(*) FROM access.step_up_grants WHERE used_at IS NOT NULL'))->toBe(0)
        ->and(DB::scalar('SELECT count(*) FROM cases.conflict_declarations WHERE cleared_at IS NOT NULL'))->toBe(0);

    cfdClear($this->supervisor, $id);

    // Already cleared: refused as such, before any step-up is asked for.
    expect(fn () => cfdClear($this->supervisor, $id))->toThrow(TransitionNotAllowed::class);
});

it('never lets the declarer clear their own declaration', function () {
    $declarer = cfdStaff('Declaring Supervisor Cfd', 'supervisor');
    $id = cfdDeclare($declarer);
    cfdStepUp($this->supervisor);
    cfdClear($this->supervisor, $id);

    // Seeing the case again, they clear others' declarations like any supervisor.
    $officers = cfdDeclare($this->officer);
    cfdStepUp($declarer);
    cfdClear($declarer, $officers);

    // Their own: hidden from them, and refused by the table even for the owner.
    $own = cfdDeclare($declarer);
    cfdStepUp($declarer);
    expect(fn () => cfdClear($declarer, $own))->toThrow(CaseNotFound::class)
        ->and(cfdError(fn () => DB::update(
            "UPDATE cases.conflict_declarations SET cleared_by = staff_id, cleared_at = clock_timestamp(), clear_reason = 'r' WHERE id = ?", [$own],
        )))->toContain('conflict_declarations_cleared_by_another')
        ->and(DB::scalar('SELECT cleared_by FROM cases.conflict_declarations WHERE id = ?', [$officers]))->toBe($declarer->id);
});

it('leaves any other exclusion of the declarer in place when clearing', function () {
    $id = cfdDeclare($this->officer);
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $this->officer->id]);
    $other = $this->case('HR-2026-CFD02', CFD_OFFICE);
    $other2 = cfdStaff('Other Officer Cfd', 'case_officer');
    cfdDeclare($other2, case: $other);
    cfdDeclare($other2);
    cfdDeclare($this->officer, case: $other);
    cfdStepUp($this->supervisor);
    cfdClear($this->supervisor, $id);

    expect(cfdSees($this->officer))->toBeFalse()
        ->and(DB::select('SELECT case_id, staff_id, source FROM cases.case_exclusions ORDER BY case_id, staff_id, source'))->toEqualCanonicalizing([
            (object) ['case_id' => $this->case, 'staff_id' => $this->officer->id, 'source' => 'manual'],
            (object) ['case_id' => $other, 'staff_id' => $this->officer->id, 'source' => 'declaration'],
            (object) ['case_id' => $this->case, 'staff_id' => $other2->id, 'source' => 'declaration'],
            (object) ['case_id' => $other, 'staff_id' => $other2->id, 'source' => 'declaration'],
        ]);
});

it('keeps a declaration: never deleted, its facts never changed, cleared once', function () {
    $id = cfdDeclare($this->officer);
    cfdStepUp($this->supervisor);
    cfdClear($this->supervisor, $id);

    expect(cfdError(fn () => DB::delete('DELETE FROM cases.conflict_declarations WHERE id = ?', [$id])))->toContain('never deleted')
        ->and(cfdError(fn () => DB::update("UPDATE cases.conflict_declarations SET clear_reason = 'Another.' WHERE id = ?", [$id])))->toContain('only cleared, once');

    $open = cfdDeclare($this->officer);
    expect(cfdError(fn () => DB::update("UPDATE cases.conflict_declarations SET reason = 'Another.' WHERE id = ?", [$open])))->toContain('only cleared, once')
        ->and(cfdError(fn () => DB::update("UPDATE cases.conflict_declarations SET declared_at = declared_at - interval '1 day' WHERE id = ?", [$open])))->toContain('only cleared, once')
        ->and(cfdError(fn () => DB::update('UPDATE cases.conflict_declarations SET staff_id = ? WHERE id = ?', [$this->supervisor->id, $open])))->toContain('only cleared, once')
        ->and(cfdError(fn () => DB::update('UPDATE cases.conflict_declarations SET case_id = ? WHERE id = ?', [$this->case('HR-2026-CFD03', CFD_OFFICE), $open])))->toContain('only cleared, once')
        ->and(cfdError(fn () => DB::update("UPDATE cases.conflict_declarations SET cleared_by = ?, cleared_at = clock_timestamp(), clear_reason = 'Cleared here.' WHERE id = ?", [$this->supervisor->id, $open])))->toBe('')
        ->and(cfdError(fn () => DB::insert("INSERT INTO cases.conflict_declarations (case_id, staff_id, reason) VALUES (?, ?, 'Once.')", [$this->case, $this->officer->id])))->toBe('')
        ->and(cfdError(fn () => DB::insert("INSERT INTO cases.conflict_declarations (case_id, staff_id, reason) VALUES (?, ?, 'Twice.')", [$this->case, $this->officer->id])))
        ->toContain('conflict_declarations_one_open');

    $other = $this->case('HR-2026-CFD04', CFD_OFFICE);
    $insert = fn (string $columns, string $values, array $bindings): string => cfdError(fn () => DB::insert(
        "INSERT INTO cases.conflict_declarations (case_id, staff_id, {$columns}) VALUES (?, ?, {$values})",
        [$other, $this->officer->id, ...$bindings],
    ));
    expect($insert('reason', '?', [" \n"]))->toContain('conflict_declarations_reason_check')
        ->and($insert('reason', '?', [str_repeat('x', 1001)]))->toContain('conflict_declarations_reason_check')
        ->and($insert('reason, cleared_by, cleared_at', "'r', ?, clock_timestamp()", [$this->supervisor->id]))->toContain('"conflict_declarations_cleared"')
        ->and($insert('reason, cleared_at, clear_reason', "'r', clock_timestamp(), 'c'", []))->toContain('"conflict_declarations_cleared"')
        ->and($insert('reason, cleared_by, cleared_at, clear_reason', "'r', ?, clock_timestamp(), ' '", [$this->supervisor->id]))->toContain('conflict_declarations_clear_reason_check');
});

it('lists a person\'s own declarations, and to supervisors those on the cases they see', function () {
    $first = cfdDeclare($this->officer, 'First reason.');
    cfdStepUp($this->supervisor);
    cfdClear($this->supervisor, $first);
    $second = cfdDeclare($this->officer, 'Second reason.');
    $other = $this->case('HR-2026-CFD02', '00000000-0000-7000-8000-000000000ee2');
    $colleague = cfdStaff('Colleague Cfd', 'case_officer');
    $third = cfdDeclare($colleague, 'Third reason.', $other);
    $elsewhereSupervisor = cfdStaff('Elsewhere Supervisor Cfd', 'supervisor', region: false);

    $mine = cfdList($this->officer);
    expect(array_column($mine, 'id'))->toBe([$second, $first])
        ->and($mine[0])->toMatchArray([
            'case_id' => $this->case, 'staff_id' => $this->officer->id, 'staff_name' => 'Officer Cfd', 'reason' => 'Second reason.',
            'cleared_by' => null, 'cleared_at' => null, 'clear_reason' => null,
        ])
        ->and($mine[1])->toMatchArray(['cleared_by' => $this->supervisor->id, 'clear_reason' => 'Checked with the declarer: a distant relation only.'])
        ->and(array_column(cfdList($this->officer, openOnly: true), 'id'))->toBe([$second])
        ->and(array_column(cfdList($this->supervisor), 'id'))->toBe([$third, $second, $first])
        ->and(array_column(cfdList($this->supervisor, $this->case, true), 'id'))->toBe([$second])
        ->and(array_column(cfdList($elsewhereSupervisor), 'id'))->toBe([$third])
        ->and(cfdList($colleague, $this->case))->toBe([])
        ->and(cfdList(cfdStaff('Head Cfd', 'office_head')))->toBe([]);
});

it('lets only staff declare, clear or read declarations', function () {
    $callers = fn (string $function): array => array_column(DB::select(
        "SELECT r.rolname FROM pg_roles r
         WHERE r.rolname IN ('gms_citizen', 'gms_staff', 'gms_worker', 'gms_audit', 'gms_report')
           AND has_function_privilege(r.rolname, ?, 'EXECUTE')
         ORDER BY r.rolname",
        [$function],
    ), 'rolname');
    $readers = array_column(DB::select(
        "SELECT r.rolname FROM pg_roles r
         WHERE r.rolname IN ('gms_citizen', 'gms_staff', 'gms_worker', 'gms_audit', 'gms_report')
           AND has_table_privilege(r.rolname, 'cases.conflict_declarations', 'SELECT')
         ORDER BY r.rolname",
    ), 'rolname');
    $writers = array_column(DB::select(
        "SELECT r.rolname FROM pg_roles r
         WHERE r.rolname IN ('gms_citizen', 'gms_staff', 'gms_worker', 'gms_audit', 'gms_report')
           AND (has_table_privilege(r.rolname, 'cases.conflict_declarations', 'INSERT')
             OR has_table_privilege(r.rolname, 'cases.conflict_declarations', 'UPDATE')
             OR has_table_privilege(r.rolname, 'cases.conflict_declarations', 'DELETE'))",
    ), 'rolname');

    expect($callers('cases.declare_conflict(uuid, text, inet)'))->toBe(['gms_staff'])
        ->and($callers('cases.clear_conflict(uuid, text, inet)'))->toBe(['gms_staff'])
        ->and($readers)->toBe(['gms_staff'])
        ->and($writers)->toBe([]);
});
