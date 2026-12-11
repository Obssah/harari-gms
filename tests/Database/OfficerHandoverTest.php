<?php

use App\Actions\Cases\DeclareConflict;
use App\Actions\Cases\HandOverCase;
use App\Actions\Cases\ListCaseAssignments;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Handing a case to another officer of the same office (issue #232; Q57;
| Q77; Q84). Synthetic staff and cases only.
*/

/** A member of staff with $role, scoped to an office ('office', the default), another office, the region or the independent queue. */
function hovStaff(string $name, string $role, string $scope = 'office'): StaffUser
{
    $id = test()->staff($name);
    $office = match ($scope) {
        'office' => test()->office,
        'other' => test()->otherOffice,
        default => null,
    };
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $role, $office === null ? $scope : 'office', $office, test()->granter, test()->approver],
    );
    if ($scope !== 'independent_queue') {
        DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, $office]);
    }

    return StaffUser::query()->findOrFail($id);
}

function hovTombstone(string $case): void
{
    hovMove($case, 'closed');
    DB::update("UPDATE cases.cases SET filer_ref = NULL, description = NULL, description_language = NULL, incident_date = NULL,
        woreda_id = NULL, kebele_id = NULL, map_point = NULL, notice_tag = NULL, flags = '{}', tombstoned_at = now() WHERE id = ?", [$case]);
}

/** Route a case to its office and have $officer accept it (T3, T5), as the state machine would. */
function hovAccept(string $case, StaffUser $officer): void
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'assigned', state_changed_at = now() WHERE id = ?", [$case]);
    DB::select("SELECT set_config('app.staff_id', ?, true)", [$officer->id]);
    DB::update("UPDATE cases.cases SET state = 'investigation', state_changed_at = now() WHERE id = ?", [$case]);
    DB::select("SELECT set_config('app.staff_id', '', true)");
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
}

function hovMove(string $case, string $state): void
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update(
        'UPDATE cases.cases SET state = ?, state_changed_at = now(), closure_reason = ?, closed_at = ? WHERE id = ?',
        [$state, $state === 'closed' ? 'resolved' : null, $state === 'closed' ? now() : null, $case],
    );
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
}

function hovHand(StaffUser $user, StaffUser|string $officer, string $reason = 'The officer is on leave for two months.', ?string $case = null): string
{
    return app(HandOverCase::class)->handle(
        $user, $case ?? test()->case, $officer instanceof StaffUser ? $officer->id : $officer, $reason, '192.0.2.130',
    );
}

/** @return list<array<string, mixed>> */
function hovList(StaffUser $user, ?string $case = null): array
{
    return test()->asRole('gms_staff', $user->id, fn () => app(ListCaseAssignments::class)->handle($user, $case ?? test()->case));
}

/** The open assignment's officer, as the owner sees it. */
function hovOfficer(?string $case = null): ?string
{
    $officer = DB::scalar('SELECT officer_id FROM cases.assignments WHERE case_id = ? AND ended_at IS NULL', [$case ?? test()->case]);

    return is_string($officer) ? $officer : null;
}

/** The open assignment's id, as the owner sees it. */
function hovAssignment(?string $case = null): string
{
    return (string) DB::scalar('SELECT id FROM cases.assignments WHERE case_id = ? AND ended_at IS NULL', [$case ?? test()->case]);
}

/** The SQLSTATE of a statement, run in its own savepoint; '' when it passes. */
function hovState(string $sql, array $bindings = []): string
{
    DB::beginTransaction();
    try {
        DB::statement($sql, $bindings);
        DB::rollBack();

        return '';
    } catch (QueryException $e) {
        DB::rollBack();

        return (string) $e->getCode();
    }
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Hov');
    $this->approver = $this->staff('Approver Hov');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-HOV-A', 'Synthetic office A') RETURNING id");
    $this->otherOffice = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-HOV-B', 'Synthetic office B') RETURNING id");
    $this->officer = hovStaff('Officer Hov', 'case_officer');
    $this->colleague = hovStaff('Colleague Hov', 'case_officer');
    $this->supervisor = hovStaff('Supervisor Hov', 'supervisor');
    $this->case = $this->case('HR-2026-HOV01', $this->office);
    hovAccept($this->case, $this->officer);
});

it('hands the case to another officer of the office at once, keeping its state, office and history', function () {
    $before = DB::selectOne('SELECT id, assigned_at FROM cases.assignments WHERE case_id = ?', [$this->case]);

    $id = hovHand($this->supervisor, $this->colleague, "  The officer is on leave for two months.\n");

    $rows = DB::select('SELECT id, office_id, officer_id, accepted_at IS NOT NULL AS accepted, ended_at FROM cases.assignments WHERE case_id = ? ORDER BY assigned_at, id', [$this->case]);
    $handover = DB::selectOne('SELECT case_id, from_assignment_id, to_assignment_id, reason, handed_by, handed_role, handed_at FROM cases.officer_handovers WHERE id = ?', [$id]);

    expect($rows)->toHaveCount(2)
        ->and($rows[0]->id)->toBe($before->id)
        ->and($rows[0]->ended_at)->toBe($handover->handed_at)
        ->and($rows[1]->office_id)->toBe($this->office)
        ->and($rows[1]->officer_id)->toBe($this->colleague->id)
        ->and($rows[1]->accepted)->toBeTrue()
        ->and($rows[1]->ended_at)->toBeNull()
        ->and($handover)->toMatchArray(['case_id' => $this->case, 'from_assignment_id' => $before->id, 'to_assignment_id' => $rows[1]->id,
            'reason' => 'The officer is on leave for two months.', 'handed_by' => $this->supervisor->id, 'handed_role' => 'supervisor'])
        ->and(DB::selectOne('SELECT state, lead_office_id FROM cases.cases WHERE id = ?', [$this->case]))
        ->toEqual((object) ['state' => 'investigation', 'lead_office_id' => $this->office])
        ->and(DB::select("SELECT actor_ref, actor_role, case_id, subject, data, host(source_ip) AS ip FROM audit.events WHERE action = 'case.officer_handed_over'"))
        ->toEqual([(object) ['actor_ref' => $this->supervisor->id, 'actor_role' => 'supervisor', 'case_id' => $this->case,
            'subject' => 'cases.officer_handovers:'.$id, 'data' => '{}', 'ip' => '192.0.2.130']]);

    $list = hovList($this->colleague);
    expect(array_column($list, 'officer_name'))->toBe(['Officer Hov', 'Colleague Hov'])
        ->and($list[0])->toMatchArray(['handed_by' => null, 'handover_reason' => null])
        ->and($list[1])->toMatchArray(['officer_id' => $this->colleague->id, 'ended_at' => null, 'handed_by' => $this->supervisor->id,
            'handed_by_name' => 'Supervisor Hov', 'handed_role' => 'supervisor', 'handover_reason' => 'The officer is on leave for two months.']);
});

it('hands a case on again, and back, each time from the open assignment', function () {
    hovHand($this->supervisor, $this->colleague);
    $third = hovStaff('Third Hov', 'case_officer');
    hovHand($this->supervisor, $third);
    hovHand($this->supervisor, $this->officer);

    expect(array_column(hovList($this->supervisor), 'officer_name'))->toBe(['Officer Hov', 'Colleague Hov', 'Third Hov', 'Officer Hov'])
        ->and(hovOfficer())->toBe($this->officer->id)
        ->and(DB::scalar('SELECT count(*) FROM cases.assignments WHERE case_id = ? AND ended_at IS NULL', [$this->case]))->toBe(1);
});

it('moves a case away from an officer who declared a conflict on it, never to an excluded one', function () {
    app(DeclareConflict::class)->handle($this->officer, $this->case, 'The complainant is my cousin.');

    hovHand($this->supervisor, $this->colleague, 'The officer declared a conflict.');
    expect(hovOfficer())->toBe($this->colleague->id)
        ->and(fn () => hovHand($this->supervisor, $this->officer))->toThrow(InvalidArgumentException::class)
        ->and(hovOfficer())->toBe($this->colleague->id);
});

it('lets only a supervisor who sees the case hand it over, or the independent queue', function () {
    $elsewhere = hovStaff('Elsewhere Supervisor Hov', 'supervisor', 'other');
    $head = hovStaff('Head Hov', 'office_head');

    expect(fn () => hovHand($this->officer, $this->colleague))->toThrow(TransitionRefused::class)
        ->and(fn () => hovHand($head, $this->colleague))->toThrow(TransitionRefused::class)
        ->and(fn () => hovHand($elsewhere, $this->colleague))->toThrow(CaseNotFound::class)
        ->and(fn () => hovHand($this->supervisor, $this->colleague, case: '00000000-0000-7000-8000-00000000dead'))->toThrow(CaseNotFound::class)
        ->and(hovOfficer())->toBe($this->officer->id);

    $senior = $this->case('HR-2026-HOV02', $this->office, 'senior_official');
    $queue = hovStaff('Queue Hov', 'independent_queue_handler', 'independent_queue');
    $queue2 = hovStaff('Queue Two Hov', 'independent_queue_handler', 'independent_queue');
    hovAccept($senior, $queue);

    expect(fn () => hovHand($this->supervisor, $this->colleague, case: $senior))->toThrow(CaseNotFound::class)
        ->and(fn () => hovHand($queue2, $this->colleague, case: $senior))->toThrow(InvalidArgumentException::class);
    hovHand($queue2, $queue2, case: $senior);
    expect(hovOfficer($senior))->toBe($queue2->id)
        ->and(DB::scalar('SELECT handed_role FROM cases.officer_handovers WHERE case_id = ?', [$senior]))->toBe('independent_queue_handler')
        ->and(DB::scalar("SELECT actor_role FROM audit.events WHERE action = 'case.officer_handed_over' AND case_id = ?", [$senior]))->toBe('independent_queue_handler');
});

it('hands a case only to active staff who may accept cases and see it', function () {
    $triage = hovStaff('Triage Hov', 'triage_officer', 'region');
    $elsewhere = hovStaff('Elsewhere Officer Hov', 'case_officer', 'other');
    $regional = hovStaff('Regional Officer Hov', 'case_officer', 'region');
    $disabled = hovStaff('Disabled Hov', 'case_officer');
    DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = now() WHERE id = ?", [$disabled->id]);
    $ended = hovStaff('Ended Hov', 'case_officer');
    DB::update("UPDATE access.role_assignments SET valid_from = now() - interval '2 days', valid_to = now() - interval '1 day' WHERE staff_user_id = ?", [$ended->id]);
    $future = hovStaff('Future Hov', 'case_officer');
    DB::update("UPDATE access.role_assignments SET valid_from = now() + interval '1 day' WHERE staff_user_id = ?", [$future->id]);

    foreach ([$triage, $elsewhere, $disabled, $ended, $future, $this->officer, $this->supervisor, '00000000-0000-7000-8000-00000000dead'] as $officer) {
        expect(fn () => hovHand($this->supervisor, $officer))->toThrow(InvalidArgumentException::class);
    }
    expect(hovOfficer())->toBe($this->officer->id)
        ->and(DB::scalar('SELECT count(*) FROM cases.officer_handovers'))->toBe(0);

    hovHand($this->supervisor, $regional);
    expect(hovOfficer())->toBe($regional->id);
});

it('needs an officer to replace, in any state from acceptance on, closed included, never a tombstoned case', function () {
    $routed = $this->case('HR-2026-HOV03', $this->office);
    hovMove($routed, 'assigned');
    $registered = $this->case('HR-2026-HOV04', $this->office);

    expect(fn () => hovHand($this->supervisor, $this->colleague, case: $routed))->toThrow(TransitionNotAllowed::class)
        ->and(fn () => hovHand($this->supervisor, $this->colleague, case: $registered))->toThrow(TransitionNotAllowed::class);

    foreach (['awaiting_citizen', 'on_hold', 'pending_approval', 'resolved', 'closed'] as $i => $state) {
        $case = $this->case('HR-2026-HOV1'.$i, $this->office);
        hovAccept($case, $this->officer);
        hovMove($case, $state);
        hovHand($this->supervisor, $this->colleague, case: $case);
        expect(hovOfficer($case))->toBe($this->colleague->id);
    }

    $gone = $this->case('HR-2026-HOV05', $this->office);
    hovAccept($gone, $this->officer);
    hovTombstone($gone);
    expect(fn () => hovHand($this->supervisor, $this->colleague, case: $gone))->toThrow(CaseNotFound::class);
});

it('needs a reason of 1 to 1000 characters', function () {
    expect(fn () => hovHand($this->supervisor, $this->colleague, " \t\n"))->toThrow(InvalidArgumentException::class)
        ->and(fn () => hovHand($this->supervisor, $this->colleague, str_repeat('x', 1001)))->toThrow(InvalidArgumentException::class)
        ->and(hovOfficer())->toBe($this->officer->id);

    hovHand($this->supervisor, $this->colleague, str_repeat('x', 1000));
    hovHand($this->supervisor, $this->officer, 'x');
    expect(DB::select('SELECT char_length(reason) AS n FROM cases.officer_handovers ORDER BY handed_at, id'))
        ->toEqual([(object) ['n' => 1000], (object) ['n' => 1]]);
});

it('leaves the signed-in person as they were after checking the new officer', function () {
    $who = StaffContext::run($this->supervisor->id, function (): string {
        DB::select("SELECT cases.hand_over_case(?::uuid, ?::uuid, 'On leave.', NULL)", [$this->case, $this->colleague->id]);

        return (string) DB::scalar('SELECT access.current_staff_id()');
    });

    expect($who)->toBe($this->supervisor->id);
});

it('keeps a handover: never deleted or changed, its reason cleared only at the tombstone', function () {
    $id = hovHand($this->supervisor, $this->colleague);

    expect(hovState('DELETE FROM cases.officer_handovers WHERE id = ?', [$id]))->toBe('55000')
        ->and(hovState("UPDATE cases.officer_handovers SET reason = 'Another.' WHERE id = ?", [$id]))->toBe('55000')
        ->and(hovState('UPDATE cases.officer_handovers SET reason = NULL WHERE id = ?', [$id]))->toBe('55000')
        ->and(hovState("UPDATE cases.officer_handovers SET handed_role = 'office_head' WHERE id = ?", [$id]))->toBe('55000')
        ->and(hovState('UPDATE cases.officer_handovers SET handed_by = ? WHERE id = ?', [$this->officer->id, $id]))->toBe('55000')
        ->and(hovState("UPDATE cases.officer_handovers SET handed_at = handed_at - interval '1 day' WHERE id = ?", [$id]))->toBe('55000')
        ->and(hovState('UPDATE cases.officer_handovers SET from_assignment_id = to_assignment_id WHERE id = ?', [$id]))->toBe('55000');

    hovTombstone($this->case);
    expect(DB::scalar('SELECT reason FROM cases.officer_handovers WHERE id = ?', [$id]))->toBeNull()
        ->and(hovState("UPDATE cases.officer_handovers SET reason = 'Back.' WHERE id = ?", [$id]))->toBe('55000');
});

it('keeps each row whole in the table itself', function () {
    hovHand($this->supervisor, $this->colleague);
    $row = DB::selectOne('SELECT from_assignment_id AS a, to_assignment_id AS b FROM cases.officer_handovers');
    hovHand($this->supervisor, $this->officer);
    $row->c = hovAssignment();
    // An ended assignment that no handover names yet.
    $row->d = (string) DB::scalar('INSERT INTO cases.assignments (case_id, office_id, assigned_at, ended_at) VALUES (?, ?, now(), now()) RETURNING id', [$this->case, $this->office]);
    $insert = fn (string $from, string $to, string $reason = "'r'"): string => hovState(
        "INSERT INTO cases.officer_handovers (case_id, from_assignment_id, to_assignment_id, reason, handed_by, handed_role) VALUES (?, ?, ?, {$reason}, ?, 'supervisor')",
        [$this->case, $from, $to, $this->supervisor->id],
    );

    expect($insert($row->b, $row->b))->toBe('23514')
        ->and($insert($row->a, $row->d))->toBe('23505')
        ->and($insert($row->c, $row->b))->toBe('23505')
        ->and($insert($row->c, '00000000-0000-7000-8000-00000000dead'))->toBe('23503')
        ->and($insert($row->c, $row->a, "' '"))->toBe('23514');
});

it('shows assignments and handovers only to staff who see the case, and lets only staff hand over', function () {
    hovHand($this->supervisor, $this->colleague);
    $elsewhere = hovStaff('Elsewhere Hov', 'case_officer', 'other');

    expect(fn () => hovList($elsewhere))->toThrow(CaseNotFound::class)
        ->and($this->asRole('gms_staff', $elsewhere->id, fn () => DB::scalar('SELECT count(*) FROM cases.officer_handovers')))->toBe(0)
        ->and($this->asRole('gms_staff', $this->officer->id, fn () => DB::scalar('SELECT count(*) FROM cases.officer_handovers')))->toBe(1);

    $roles = "('gms_citizen', 'gms_staff', 'gms_worker', 'gms_audit', 'gms_report')";
    $callers = array_column(DB::select(
        "SELECT r.rolname FROM pg_roles r WHERE r.rolname IN {$roles} AND has_function_privilege(r.rolname, 'cases.hand_over_case(uuid, uuid, text, inet)', 'EXECUTE') ORDER BY r.rolname",
    ), 'rolname');
    $table = fn (string $privilege): array => array_column(DB::select(
        "SELECT r.rolname FROM pg_roles r WHERE r.rolname IN {$roles} AND has_table_privilege(r.rolname, 'cases.officer_handovers', ?) ORDER BY r.rolname",
        [$privilege],
    ), 'rolname');

    expect($callers)->toBe(['gms_staff'])
        ->and($table('SELECT'))->toBe(['gms_staff'])
        ->and([...$table('INSERT'), ...$table('UPDATE'), ...$table('DELETE')])->toBe([]);
});
