<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| The case state machine (domain-model.md §1.3, §1.8; data-model.md §6,
| §11 rules 4 and 5; issue #62). Synthetic data only; every test is rolled
| back.
|
| SQLSTATEs the transition function raises:
| - 42501 insufficient_privilege: the actor may not do this
| - 55000 object_not_in_prerequisite_state: not from this state
| - 22023 invalid_parameter_value: a needed value is missing or wrong
| - P0002 no_data_found: no such case, or one the actor cannot see
| - 23514 check_violation: a table rule (four-eyes, one appeal)
*/

const SM_OFFICE_A = '00000000-0000-7000-8000-0000000005a1';
const SM_OFFICE_B = '00000000-0000-7000-8000-0000000005b1';
const SM_OFFICE_C = '00000000-0000-7000-8000-0000000005c1';

function smAssign(string $staffId, string $role, string $scopeKind = 'region'): void
{
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, ?, ?, ?)',
        [$staffId, $role, $scopeKind, test()->granter, test()->approver],
    );
}

/** A staff member with these roles, who sees every case (regional scope) unless an office is given. */
function smStaff(string $name, array $roles, ?string $office = null): string
{
    $id = test()->staff($name);
    foreach ($roles as $role) {
        smAssign($id, $role);
    }
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, $office]);

    return $id;
}

/**
 * One staff transition as gms_staff, in its own savepoint. Returns the
 * transition code, or "error:<SQLSTATE>".
 *
 * @param  array{reason?: string, closure?: string, office?: string, primary?: string, step_up?: bool}  $args
 */
function smAct(?string $staffId, string $caseId, string $action, string $role, array $args = []): string
{
    DB::beginTransaction();

    try {
        DB::statement('SET LOCAL ROLE gms_staff');
        DB::select("SELECT set_config('app.staff_id', ?, true)", [$staffId ?? '']);

        if ($args['step_up'] ?? false) {
            DB::select('SELECT access.record_step_up(?, ?::uuid)', ['case.'.$action, $caseId]);
        }

        // T17 and T18 go through cases.decide_appeal, with written reasons (issue #176).
        $code = in_array($action, ['uphold_appeal', 'dismiss_appeal'], true)
            ? (string) DB::scalar(
                "SELECT cases.decide_appeal(?::uuid, ?, ?, 'Synthetic: the reasons for the decision.', 'en', ?::uuid, ?::inet)",
                [$caseId, $action === 'uphold_appeal' ? 'upheld' : 'dismissed', $args['reason'] ?? null, $args['office'] ?? null, '10.20.0.5'],
            )
            : (string) DB::scalar(
                'SELECT cases.staff_transition(?::uuid, ?, ?, ?, ?, ?::uuid, ?::uuid, ?::inet)',
                [$caseId, $action, $role, $args['reason'] ?? null, $args['closure'] ?? null,
                    $args['office'] ?? null, $args['primary'] ?? null, '10.20.0.5'],
            );

        // SET LOCAL outlives the savepoint; undo it by hand.
        DB::statement('RESET ROLE');
        DB::select("SELECT set_config('app.staff_id', '', true)");
        DB::commit();

        return $code;
    } catch (QueryException $e) {
        DB::rollBack();

        return 'error:'.$e->getCode();
    }
}

/** T7 with its question, as gms_staff (issue #137). Returns the request id, or "error:<SQLSTATE>". */
function smRequestInformation(string $staffId, string $caseId): string
{
    DB::beginTransaction();

    try {
        DB::statement('SET LOCAL ROLE gms_staff');
        DB::select("SELECT set_config('app.staff_id', ?, true)", [$staffId]);
        $id = (string) DB::scalar(
            "SELECT messaging.request_information(?::uuid, 'Synthetic: please send the permit number.', 'en', ?::inet)",
            [$caseId, '10.20.0.5'],
        );
        DB::statement('RESET ROLE');
        DB::select("SELECT set_config('app.staff_id', '', true)");
        DB::commit();

        return $id;
    } catch (QueryException $e) {
        DB::rollBack();

        return 'error:'.$e->getCode();
    }
}

/** A citizen transition, as the citizen functions will call it. */
function smCitizen(string $caseId, string $action): string
{
    DB::beginTransaction();

    try {
        $code = (string) DB::scalar(
            "SELECT cases.apply_transition(?::uuid, ?, 'citizen', NULL, NULL, NULL, NULL, NULL, NULL, NULL)",
            [$caseId, $action],
        );
        DB::commit();

        return $code;
    } catch (QueryException $e) {
        DB::rollBack();

        return 'error:'.$e->getCode();
    }
}

/** A system transition as gms_worker. */
function smSystem(string $caseId, string $action): string
{
    DB::beginTransaction();

    try {
        DB::statement('SET LOCAL ROLE gms_worker');
        $code = (string) DB::scalar('SELECT cases.system_transition(?::uuid, ?)', [$caseId, $action]);
        DB::statement('RESET ROLE');
        DB::commit();

        return $code;
    } catch (QueryException $e) {
        DB::rollBack();

        return 'error:'.$e->getCode();
    }
}

/** The message of the error $callback raises, in its own savepoint; '' if none. */
function smError(Closure $callback): string
{
    DB::beginTransaction();

    try {
        $callback();
        DB::commit();

        return '';
    } catch (QueryException $e) {
        DB::rollBack();

        return $e->getMessage();
    }
}

/** Put a case straight into a state, as test set-up (the superuser may set the guard's flag). */
function smForce(string $caseId, array $columns): void
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    $sets = implode(', ', array_map(fn (string $c): string => "{$c} = ?", array_keys($columns)));
    DB::update("UPDATE cases.cases SET {$sets} WHERE id = ?", [...array_values($columns), $caseId]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
}

/** $staffId has claimed the case's appeal (issue #174); set directly, so apply_transition's own rules are what is tested. */
function smClaim(string $caseId, string $staffId): void
{
    DB::insert(
        "INSERT INTO cases.appeals (case_id, grounds_code, appellate_officer_id) VALUES (?, 'unfair', ?)
         ON CONFLICT (case_id) DO UPDATE SET appellate_officer_id = EXCLUDED.appellate_officer_id",
        [$caseId, $staffId],
    );
}

function smCase(string $caseId): object
{
    return DB::selectOne('SELECT * FROM cases.cases WHERE id = ?', [$caseId]);
}

/** @return list<object> */
function smEvents(string $caseId): array
{
    return DB::select(
        'SELECT actor_kind, actor_ref, actor_role, action, subject, data, host(source_ip) AS source_ip
         FROM audit.events WHERE case_id = ? ORDER BY id',
        [$caseId],
    );
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Sm');
    $this->approver = $this->staff('Approver Sm');
    $this->triage = smStaff('Triage Sm', ['triage_officer']);
    $this->officer = smStaff('Officer Sm', ['case_officer']);
    $this->supervisor = smStaff('Supervisor Sm', ['supervisor']);
    $this->appellate = smStaff('Appellate Sm', ['appellate_officer']);
    $this->case = $this->case('GMS-2019-000501', null);
});

/** Walk a case from registered to investigation at office A. */
function smToInvestigation(string $caseId): void
{
    expect(smAct(test()->triage, $caseId, 'start_triage', 'triage_officer'))->toBe('T2')
        ->and(smAct(test()->triage, $caseId, 'route_case', 'triage_officer', ['office' => SM_OFFICE_A]))->toBe('T3')
        ->and(smAct(test()->officer, $caseId, 'accept_case', 'case_officer'))->toBe('T5');
}

it('holds T2–T22 as rules, and nothing else', function () {
    $codes = DB::select('SELECT DISTINCT code FROM cases.transition_rules');
    $codes = array_map(fn (object $r): string => $r->code, $codes);
    sort($codes, SORT_NATURAL);

    expect($codes)->toBe(array_map(fn (int $n): string => "T{$n}", range(2, 22)))
        ->and((int) DB::scalar("SELECT count(*) FROM cases.transition_rules WHERE to_state = 'closed' AND from_state = 'closed'"))->toBe(0);
});

it('walks a case from registered to closed, one audit event per transition', function () {
    smToInvestigation($this->case);

    expect(smRequestInformation($this->officer, $this->case))->toBeString()
        ->and(smCase($this->case)->state)->toBe('awaiting_citizen')
        ->and(smCitizen($this->case, 'provide_information'))->toBe('T8')
        ->and(smAct($this->officer, $this->case, 'propose_resolution', 'case_officer', ['reason' => 'remedied']))->toBe('T11')
        ->and(smAct($this->supervisor, $this->case, 'approve_resolution', 'supervisor', ['step_up' => true]))->toBe('T12')
        ->and(smSystem($this->case, 'close_after_rating'))->toBe('T15');

    $case = smCase($this->case);
    expect($case->state)->toBe('closed')
        ->and($case->closure_reason)->toBe('resolved')
        ->and($case->closed_at)->not->toBeNull()
        ->and($case->lead_office_id)->toBe(SM_OFFICE_A);

    // T7 also posts its question to the thread (message.posted, issue #137).
    $all = smEvents($this->case);
    $events = array_values(array_filter($all, fn (object $e): bool => $e->action !== 'message.posted'));
    expect(count($all) - count($events))->toBe(1);

    $steps = array_map(function (object $e): string {
        $data = json_decode($e->data, true);

        return "{$data['transition']} {$data['from']}>{$data['to']}";
    }, $events);

    expect($steps)->toBe([
        't2 registered>triage',
        't3 triage>assigned',
        't5 assigned>investigation',
        't7 investigation>awaiting_citizen',
        't8 awaiting_citizen>investigation',
        't11 investigation>pending_approval',
        't12 pending_approval>resolved',
        't15 resolved>closed',
    ]);

    foreach ($events as $event) {
        expect($event->action)->toBe('case.state_changed')
            ->and($event->subject)->toBe("cases.cases:{$this->case}");
    }

    $byKind = fn (string $kind): array => array_values(array_filter($events, fn (object $e): bool => $e->actor_kind === $kind));
    expect($byKind('citizen')[0]->actor_ref)->toBeNull()
        ->and($byKind('citizen')[0]->source_ip)->toBeNull()
        ->and($byKind('system')[0]->source_ip)->toBeNull()
        ->and($byKind('staff')[0]->actor_role)->toBe('triage_officer')
        ->and($byKind('staff')[0]->source_ip)->toBe('10.20.0.5');

    $verify = DB::selectOne('SELECT * FROM audit.verify(NULL, NULL)');
    expect($verify->first_bad_id)->toBeNull();
});

it('refuses a state change outside the transition function, even for the owner', function () {
    expect(smError(fn () => DB::update("UPDATE cases.cases SET state = 'closed', closure_reason = 'withdrawn', closed_at = now() WHERE id = ?", [$this->case])))
        ->toContain('only through cases.apply_transition')
        ->and(smError(fn () => DB::update('UPDATE cases.cases SET lead_office_id = ? WHERE id = ?', [SM_OFFICE_B, $this->case])))
        ->toContain('only through cases.apply_transition')
        ->and(smError(fn () => DB::insert("INSERT INTO cases.cases (reference, state, closure_reason, closed_at) VALUES ('GMS-2019-000599', 'closed', 'withdrawn', now())")))
        ->toContain('starts as registered')
        ->and(smError(fn () => DB::update("UPDATE cases.cases SET sensitivity = 'sensitive' WHERE id = ?", [$this->case])))
        ->toBe('');
});

it('lets staff change a case only through the function', function () {
    expect($this->asRole('gms_staff', $this->triage, fn () => $this->isDenied(
        fn () => DB::update("UPDATE cases.cases SET state = 'triage' WHERE id = ?", [$this->case])
    )))->toBeTrue()
        ->and($this->asRole('gms_staff', $this->triage, fn () => $this->isDenied(
            fn () => DB::select("SELECT cases.apply_transition(?::uuid, 'start_triage', 'staff', ?::uuid, 'triage_officer', NULL, NULL, NULL, NULL, NULL)", [$this->case, $this->triage])
        )))->toBeTrue()
        ->and($this->asRole('gms_staff', $this->triage, fn () => $this->isDenied(
            fn () => DB::select("SELECT cases.system_transition(?::uuid, 'close_after_rating')", [$this->case])
        )))->toBeTrue()
        ->and($this->asRole('gms_worker', null, fn () => $this->isDenied(
            fn () => DB::select("SELECT cases.staff_transition(?::uuid, 'start_triage', 'triage_officer')", [$this->case])
        )))->toBeTrue();
});

it('refuses a transition that does not start from the case state, and writes no event', function () {
    expect(smAct($this->officer, $this->case, 'accept_case', 'case_officer'))->toBe('error:55000')
        ->and(smAct($this->triage, $this->case, 'no_such_action', 'triage_officer'))->toBe('error:55000')
        ->and(smEvents($this->case))->toBe([])
        ->and(smCase($this->case)->state)->toBe('registered');
});

it('refuses a role the person does not hold, or that may not take the action', function () {
    expect(smAct($this->officer, $this->case, 'start_triage', 'case_officer'))->toBe('error:42501')
        ->and(smAct($this->officer, $this->case, 'start_triage', 'triage_officer'))->toBe('error:42501');

    DB::update("UPDATE access.role_assignments SET valid_from = now() - interval '2 days', valid_to = now() - interval '1 day' WHERE staff_user_id = ?", [$this->triage]);
    expect(smAct($this->triage, $this->case, 'start_triage', 'triage_officer'))->toBe('error:42501');
});

it('acts only for the signed-in staff member', function () {
    $otherTriage = smStaff('Triage Two Sm', ['triage_officer']);

    DB::select("SELECT set_config('app.staff_id', ?, true)", [$this->triage]);
    $error = smError(fn () => DB::select(
        "SELECT cases.apply_transition(?::uuid, 'start_triage', 'staff', ?::uuid, 'triage_officer', NULL, NULL, NULL, NULL, NULL)",
        [$this->case, $otherTriage],
    ));
    DB::select("SELECT set_config('app.staff_id', '', true)");

    expect($error)->toContain('signed-in staff member');
});

it('keeps the actor kinds apart: staff, citizen and system', function () {
    expect(smCitizen($this->case, 'start_triage'))->toBe('error:42501')
        ->and(smAct($this->triage, $this->case, 'withdraw_case', 'triage_officer'))->toBe('error:42501')
        ->and(smSystem($this->case, 'start_triage'))->toBe('error:42501');
});

it('hides the case from excluded staff and from no one signed in', function () {
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'reported_official')", [$this->case, $this->triage]);

    expect(smAct($this->triage, $this->case, 'start_triage', 'triage_officer'))->toBe('error:P0002')
        ->and(smAct(null, $this->case, 'start_triage', 'triage_officer'))->toBe('error:P0002');
});

it('needs the reason code, office and closure reason the rule asks for', function () {
    expect(smAct($this->triage, $this->case, 'close_early', 'triage_officer', ['closure' => 'redirected']))->toBe('error:22023')
        ->and(smAct($this->triage, $this->case, 'close_early', 'triage_officer', ['reason' => 'out_of_scope']))->toBe('error:22023')
        ->and(smAct($this->triage, $this->case, 'close_early', 'triage_officer', ['reason' => 'out_of_scope', 'closure' => 'withdrawn']))->toBe('error:22023')
        ->and(smAct($this->triage, $this->case, 'start_triage', 'triage_officer'))->toBe('T2')
        ->and(smAct($this->triage, $this->case, 'route_case', 'triage_officer'))->toBe('error:22023')
        ->and(smAct($this->triage, $this->case, 'close_early', 'triage_officer', ['reason' => 'out_of_scope', 'closure' => 'redirected']))->toBe('T4')
        ->and(smCase($this->case)->closure_reason)->toBe('redirected');
});

it('enforces four-eyes and step-up on approval (T12)', function () {
    $both = smStaff('Officer Supervisor Sm', ['case_officer', 'supervisor']);
    smToInvestigation($this->case);

    expect(smAct($both, $this->case, 'propose_resolution', 'case_officer', ['reason' => 'remedied']))->toBe('T11')
        ->and(smAct($both, $this->case, 'approve_resolution', 'supervisor', ['step_up' => true]))->toBe('error:23514')
        ->and(smAct($this->supervisor, $this->case, 'approve_resolution', 'supervisor'))->toBe('error:42501')
        ->and(smAct($this->supervisor, $this->case, 'approve_resolution', 'supervisor', ['step_up' => true]))->toBe('T12');

    $proposal = DB::selectOne('SELECT * FROM cases.resolution_proposals WHERE case_id = ?', [$this->case]);
    expect($proposal->decision)->toBe('approved')
        ->and($proposal->decided_by)->toBe($this->supervisor)
        ->and($proposal->step_up_grant_id)->not->toBeNull();
});

it('returns a proposal for more work, and takes a new one after', function () {
    smToInvestigation($this->case);

    expect(smAct($this->officer, $this->case, 'propose_resolution', 'case_officer', ['reason' => 'remedied']))->toBe('T11')
        ->and(smAct($this->supervisor, $this->case, 'return_proposal', 'supervisor'))->toBe('error:22023')
        ->and(smAct($this->supervisor, $this->case, 'return_proposal', 'supervisor', ['reason' => 'needs_evidence']))->toBe('T13')
        ->and(smAct($this->officer, $this->case, 'propose_resolution', 'case_officer', ['reason' => 'remedied']))->toBe('T11')
        ->and((int) DB::scalar('SELECT count(*) FROM cases.resolution_proposals WHERE case_id = ?', [$this->case]))->toBe(2);
});

it('allows one appeal per case', function () {
    smForce($this->case, ['state' => 'resolved', 'lead_office_id' => SM_OFFICE_A]);
    expect(smCitizen($this->case, 'lodge_appeal'))->toBe('T14');
    smClaim($this->case, $this->appellate);
    expect(smAct($this->appellate, $this->case, 'dismiss_appeal', 'appellate_officer', ['reason' => 'decision_stands', 'step_up' => true]))->toBe('T18')
        ->and(smCitizen($this->case, 'lodge_appeal'))->toBe('error:55000');

    $other = $this->case('GMS-2019-000502', SM_OFFICE_A);
    smForce($other, ['state' => 'closed', 'closure_reason' => 'not_accepted', 'closed_at' => now(), 'appeal_count' => 1]);
    expect(smCitizen($other, 'lodge_appeal'))->toBe('error:42501');

    expect(smError(fn () => smForce($other, ['appeal_count' => 2])))->toContain('cases_one_appeal');
});

it('lets only redirected and not-accepted closures be appealed (T16)', function () {
    smForce($this->case, ['state' => 'closed', 'closure_reason' => 'withdrawn', 'closed_at' => now()]);
    expect(smCitizen($this->case, 'lodge_appeal'))->toBe('error:55000');

    smForce($this->case, ['closure_reason' => 'redirected']);
    expect(smCitizen($this->case, 'lodge_appeal'))->toBe('T16')
        ->and(smCase($this->case)->closure_reason)->toBeNull()
        ->and(smCase($this->case)->closed_at)->toBeNull();
});

it('keeps the appellate officer outside the lead office, and apart from the approver', function () {
    $inside = smStaff('Appellate Inside Sm', ['appellate_officer'], SM_OFFICE_A);
    $approverToo = smStaff('Supervisor Appellate Sm', ['supervisor', 'appellate_officer']);

    smToInvestigation($this->case);
    smAct($this->officer, $this->case, 'propose_resolution', 'case_officer', ['reason' => 'remedied']);
    expect(smAct($approverToo, $this->case, 'approve_resolution', 'supervisor', ['step_up' => true]))->toBe('T12')
        ->and(smCitizen($this->case, 'lodge_appeal'))->toBe('T14');
    smClaim($this->case, $inside);
    expect(smAct($inside, $this->case, 'uphold_appeal', 'appellate_officer', ['reason' => 'new_facts', 'office' => SM_OFFICE_B, 'step_up' => true]))->toBe('error:42501');
    smClaim($this->case, $approverToo);
    expect(smAct($approverToo, $this->case, 'uphold_appeal', 'appellate_officer', ['reason' => 'new_facts', 'office' => SM_OFFICE_B, 'step_up' => true]))->toBe('error:42501');
    smClaim($this->case, $this->appellate);
    expect(smAct($this->appellate, $this->case, 'uphold_appeal', 'appellate_officer', ['reason' => 'new_facts', 'office' => SM_OFFICE_B, 'step_up' => true]))->toBe('T17');

    expect(smCase($this->case))
        ->state->toBe('assigned')
        ->lead_office_id->toBe(SM_OFFICE_B);
});

it('caps transfers: after two, only a supervisor transfers, once (A28)', function () {
    smToInvestigation($this->case);

    expect(smAct($this->officer, $this->case, 'transfer_case', 'case_officer', ['reason' => 'wrong_office', 'office' => SM_OFFICE_A]))->toBe('error:22023')
        ->and(smAct($this->officer, $this->case, 'transfer_case', 'case_officer', ['office' => SM_OFFICE_B]))->toBe('error:22023')
        ->and(smAct($this->officer, $this->case, 'transfer_case', 'case_officer', ['reason' => 'wrong_office', 'office' => SM_OFFICE_B]))->toBe('T6')
        ->and(smAct($this->officer, $this->case, 'transfer_case', 'case_officer', ['reason' => 'wrong_office', 'office' => SM_OFFICE_C]))->toBe('T6')
        ->and(smAct($this->officer, $this->case, 'transfer_case', 'case_officer', ['reason' => 'wrong_office', 'office' => SM_OFFICE_A]))->toBe('error:42501')
        ->and(smAct($this->supervisor, $this->case, 'transfer_case', 'supervisor', ['reason' => 'fixed_lead', 'office' => SM_OFFICE_A]))->toBe('T6')
        ->and(smAct($this->supervisor, $this->case, 'transfer_case', 'supervisor', ['reason' => 'fixed_lead', 'office' => SM_OFFICE_B]))->toBe('error:42501');

    expect(smCase($this->case))
        ->state->toBe('assigned')
        ->transfer_count->toBe(3)
        ->lead_office_id->toBe(SM_OFFICE_A);
});

it('merges into another open case, and a reopen clears the pointer', function () {
    $primary = $this->case('GMS-2019-000503', null);

    expect(smAct($this->supervisor, $this->case, 'merge_case', 'supervisor', ['primary' => $primary]))->toBe('error:42501')
        ->and(smAct($this->supervisor, $this->case, 'merge_case', 'supervisor', ['primary' => $this->case, 'step_up' => true]))->toBe('error:22023')
        ->and(smAct($this->supervisor, $this->case, 'merge_case', 'supervisor', ['step_up' => true]))->toBe('error:22023')
        ->and(smAct($this->supervisor, $this->case, 'merge_case', 'supervisor', ['primary' => $primary, 'step_up' => true]))->toBe('T21')
        ->and(smCase($this->case)->closure_reason)->toBe('merged')
        ->and(smCase($this->case)->primary_case_id)->toBe($primary);

    $third = $this->case('GMS-2019-000504', null);
    expect(smAct($this->supervisor, $third, 'merge_case', 'supervisor', ['primary' => $this->case, 'step_up' => true]))->toBe('error:22023');

    expect(smAct($this->supervisor, $this->case, 'reopen_case', 'supervisor', ['reason' => 'merged_in_error', 'step_up' => true]))->toBe('T22')
        ->and(smCase($this->case)->primary_case_id)->toBeNull()
        ->and(smCase($this->case)->state)->toBe('investigation');
});

it('reopens only with step-up and a reason, and never a withdrawn case (T22)', function () {
    smForce($this->case, ['state' => 'closed', 'closure_reason' => 'no_response', 'closed_at' => now()]);

    expect(smAct($this->supervisor, $this->case, 'reopen_case', 'supervisor', ['reason' => 'closed_in_error']))->toBe('error:42501')
        ->and(smAct($this->supervisor, $this->case, 'reopen_case', 'supervisor', ['step_up' => true]))->toBe('error:22023')
        ->and(smAct($this->supervisor, $this->case, 'reopen_case', 'supervisor', ['reason' => 'closed_in_error', 'step_up' => true]))->toBe('T22');

    $withdrawn = $this->case('GMS-2019-000505', null);
    expect(smCitizen($withdrawn, 'withdraw_case'))->toBe('T19')
        ->and(smAct($this->supervisor, $withdrawn, 'reopen_case', 'supervisor', ['reason' => 'closed_in_error', 'step_up' => true]))->toBe('error:55000');
});

it('lets the independent queue act on senior-official cases only', function () {
    $handler = $this->staff('Queue Handler Sm');
    smAssign($handler, 'independent_queue_handler', 'independent_queue');
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, NULL)', [$handler]);

    $senior = $this->case('GMS-2019-000506', SM_OFFICE_A, 'senior_official');
    smForce($senior, ['state' => 'assigned']);
    smForce($this->case, ['state' => 'assigned', 'lead_office_id' => SM_OFFICE_A]);

    expect(smAct($this->officer, $senior, 'accept_case', 'case_officer'))->toBe('error:P0002')
        ->and(smAct($handler, $senior, 'accept_case', 'independent_queue_handler'))->toBe('T5')
        ->and(smAct($handler, $this->case, 'accept_case', 'independent_queue_handler'))->toBe('error:42501');
});

it('shows resolution proposals only on cases the person can see', function () {
    smToInvestigation($this->case);
    smAct($this->officer, $this->case, 'propose_resolution', 'case_officer', ['reason' => 'remedied']);

    $excluded = smStaff('Excluded Sm', ['supervisor']);
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'line_manager')", [$this->case, $excluded]);

    $count = fn (?string $staffId): int => $this->asRole('gms_staff', $staffId,
        fn () => (int) DB::scalar('SELECT count(*) FROM cases.resolution_proposals'));

    expect($count($this->supervisor))->toBe(1)
        ->and($count($excluded))->toBe(0)
        ->and($count(null))->toBe(0)
        ->and(smAct($excluded, $this->case, 'approve_resolution', 'supervisor', ['step_up' => true]))->toBe('error:P0002');
});

it('caps transfers by the policy version the case was registered with (#131)', function () {
    DB::insert(
        "INSERT INTO sla.sla_policy_versions (policy_id, version, ack_paper_working_days, first_response_working_days, resolution_days,
            appeal_days, rating_window_days, transfer_cap, no_reply_days_with_channel, no_reply_days_without_channel, reopen_days,
            at_risk_pct, extension_max_days, extension_max_count)
         SELECT v.policy_id, v.version + 1, v.ack_paper_working_days, v.first_response_working_days, v.resolution_days,
            v.appeal_days, v.rating_window_days, 1, v.no_reply_days_with_channel, v.no_reply_days_without_channel, v.reopen_days,
            v.at_risk_pct, v.extension_max_days, v.extension_max_count
         FROM sla.sla_policy_versions v JOIN sla.sla_policies p ON p.id = v.policy_id
         WHERE p.category_id IS NULL AND p.priority = 'standard'
         ORDER BY v.version DESC LIMIT 1",
    );
    $case = $this->case('GMS-2019-000599', null);
    smToInvestigation($case);
    smToInvestigation($this->case);

    expect(smAct($this->officer, $case, 'transfer_case', 'case_officer', ['reason' => 'wrong_office', 'office' => SM_OFFICE_B]))->toBe('T6')
        ->and(smAct($this->officer, $case, 'transfer_case', 'case_officer', ['reason' => 'wrong_office', 'office' => SM_OFFICE_C]))->toBe('error:42501')
        ->and(smAct($this->supervisor, $case, 'transfer_case', 'supervisor', ['reason' => 'fixed_lead', 'office' => SM_OFFICE_C]))->toBe('T6')
        ->and(smAct($this->supervisor, $case, 'transfer_case', 'supervisor', ['reason' => 'fixed_lead', 'office' => SM_OFFICE_A]))->toBe('error:42501')
        // the case registered before the new version keeps a cap of 2
        ->and(smAct($this->officer, $this->case, 'transfer_case', 'case_officer', ['reason' => 'wrong_office', 'office' => SM_OFFICE_B]))->toBe('T6')
        ->and(smAct($this->officer, $this->case, 'transfer_case', 'case_officer', ['reason' => 'wrong_office', 'office' => SM_OFFICE_C]))->toBe('T6');
});

it('keeps an excluded person out in every state and from every staff transition (domain model §1.8 rule 4)', function () {
    $roles = ['triage_officer', 'case_officer', 'supervisor', 'appellate_officer'];
    $excluded = smStaff('Excluded Every Sm', $roles);
    $colleague = smStaff('Colleague Every Sm', $roles);
    $other = $this->case('GMS-2019-000598', SM_OFFICE_A);
    $args = [
        'route_case' => ['office' => SM_OFFICE_B],
        'close_early' => ['reason' => 'out_of_scope', 'closure' => 'redirected'],
        'transfer_case' => ['reason' => 'wrong_office', 'office' => SM_OFFICE_B],
        'put_on_hold' => ['reason' => 'court_case'],
        'propose_resolution' => ['reason' => 'remedied'],
        'approve_resolution' => ['step_up' => true],
        'return_proposal' => ['reason' => 'needs_evidence'],
        'uphold_appeal' => ['reason' => 'new_facts', 'office' => SM_OFFICE_B, 'step_up' => true],
        'dismiss_appeal' => ['reason' => 'decision_stands', 'step_up' => true],
        'merge_case' => ['primary' => $other, 'step_up' => true],
        'reopen_case' => ['reason' => 'closed_in_error', 'step_up' => true],
    ];
    $rules = DB::select(
        "SELECT code, action, from_state, (SELECT array_agg(x ORDER BY x) FROM unnest(roles) x WHERE x <> 'independent_queue_handler') AS roles
         FROM cases.transition_rules WHERE actor_kind = 'staff' ORDER BY substring(code FROM 2)::int, action, from_state",
    );
    // T7 and T9 have their own functions (issues #137, #154); the rest go through cases.staff_transition.
    $try = function (string $staffId, string $action, string $role) use ($args): string {
        if ($action === 'request_information') {
            $id = smRequestInformation($staffId, $this->case);

            return str_starts_with($id, 'error:') ? $id : 'T7';
        }
        if ($action !== 'put_on_hold') {
            return smAct($staffId, $this->case, $action, $role, $args[$action] ?? []);
        }
        DB::beginTransaction();
        try {
            DB::statement('SET LOCAL ROLE gms_staff');
            DB::select("SELECT set_config('app.staff_id', ?, true)", [$staffId]);
            DB::select(
                "SELECT cases.put_on_hold(?::uuid, 'court_case', 'Synthetic: a court case decides this first.', 'en', ?::date, NULL)",
                [$this->case, now('Africa/Addis_Ababa')->addDays(14)->toDateString()],
            );
            DB::statement('RESET ROLE');
            DB::select("SELECT set_config('app.staff_id', '', true)");
            DB::commit();

            return 'T9';
        } catch (QueryException $e) {
            DB::rollBack();

            return 'error:'.$e->getCode();
        }
    };
    $sees = fn (string $staffId): int => $this->asRole('gms_staff', $staffId,
        fn (): int => (int) DB::scalar('SELECT count(*) FROM cases.cases WHERE id = ?', [$this->case]));
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $excluded]);

    $states = [];
    $tried = [];
    foreach ($rules as $rule) {
        smForce($this->case, ['state' => $rule->from_state, 'lead_office_id' => SM_OFFICE_A] + ($rule->from_state === 'closed'
            ? ['closure_reason' => 'no_response', 'closed_at' => now()]
            : ['closure_reason' => null, 'closed_at' => null]) + ['primary_case_id' => null]);
        $states[$rule->from_state] = [$sees($excluded), $sees($colleague)];

        foreach (explode(',', trim($rule->roles, '{}')) as $role) {
            // The colleague is not refused as unknown, so the check below could fail.
            DB::beginTransaction();
            $control = $try($colleague, $rule->action, $role);
            DB::rollBack();

            $tried["{$rule->code} {$rule->action} from {$rule->from_state} as {$role}"] = [
                $try($excluded, $rule->action, $role),
                $control === 'error:P0002' ? 'colleague refused as unknown' : 'colleague not refused as unknown',
                smCase($this->case)->state,
            ];
        }
    }

    expect($states)->toHaveCount(10)
        ->and(array_values(array_unique(array_map(fn (array $s): string => implode('/', $s), $states))))->toBe(['0/1'])
        ->and(count($tried))->toBeGreaterThanOrEqual(30);
    foreach ($tried as $name => [$code, $control, $state]) {
        $from = explode(' ', explode(' from ', $name)[1])[0];
        expect([$code, $control, $state])->toBe(['error:P0002', 'colleague not refused as unknown', $from], $name);
    }
});
