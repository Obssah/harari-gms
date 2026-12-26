<?php

use App\Actions\Citizen\CitizenCaseActions;
use App\Actions\Intake\OpenReceipt;
use App\Actions\Intake\RegisterCase;
use App\Domain\Intake\ReceiptOutcome;
use App\Domain\Intake\Submission;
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

/** T9 with its public reason and review date, as gms_staff (issue #154). Returns the hold id, or "error:<SQLSTATE>". */
function smHold(string $staffId, string $caseId, string $reasonCode): string
{
    $reviewOn = now('Africa/Addis_Ababa')->addDays(14)->toDateString();
    DB::beginTransaction();

    try {
        DB::statement('SET LOCAL ROLE gms_staff');
        DB::select("SELECT set_config('app.staff_id', ?, true)", [$staffId]);
        $id = (string) DB::scalar(
            "SELECT cases.put_on_hold(?::uuid, ?, 'Synthetic: a court case decides this first.', 'en', ?::date, ?::inet)",
            [$caseId, $reasonCode, $reviewOn, '10.20.0.5'],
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

/** Make the open information request on the case 28 days old: with no channel, T20 may follow (issue #150). */
function smOverdue(string $caseId): void
{
    DB::statement('ALTER TABLE messaging.information_requests DISABLE TRIGGER USER');
    DB::update("UPDATE messaging.information_requests SET opened_at = clock_timestamp() - interval '28 days 1 minute' WHERE case_id = ?", [$caseId]);
    DB::statement('ALTER TABLE messaging.information_requests ENABLE TRIGGER USER');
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

it('reaches resolved only from pending_approval, by T12 (domain model §1.8 rule 2)', function () {
    $into = DB::select("SELECT DISTINCT from_state, code FROM cases.transition_rules WHERE to_state = 'resolved' ORDER BY 1, 2");

    expect(array_map(fn (object $r): string => "{$r->code} {$r->from_state}", $into))->toBe(['T12 pending_approval']);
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

it('shows gms_staff no row of any case table without app.staff_id (data model §11 rule 3)', function () {
    smToInvestigation($this->case);
    smRequestInformation($this->officer, $this->case);
    smCitizen($this->case, 'provide_information');
    smAct($this->officer, $this->case, 'propose_resolution', 'case_officer', ['reason' => 'remedied']);

    // Every table with a case column the staff role may read: cases.cases
    // itself and each table that refers to a case.
    $tables = DB::select(<<<'SQL'
        WITH t AS MATERIALIZED (
          SELECT c.oid, format('%I.%I', n.nspname, c.relname) AS name, CASE WHEN c.oid = 'cases.cases'::regclass THEN 'id' ELSE 'case_id' END AS col
          FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
          WHERE c.relkind IN ('r', 'p') AND NOT c.relispartition AND n.nspname <> 'information_schema' AND n.nspname !~ '^pg_'
            AND (c.oid = 'cases.cases'::regclass OR EXISTS (
                  SELECT 1 FROM pg_attribute a WHERE a.attrelid = c.oid AND a.attname = 'case_id' AND NOT a.attisdropped))
        )
        SELECT name, col FROM t WHERE has_column_privilege('gms_staff', t.oid, t.col, 'SELECT') ORDER BY 1
        SQL);
    $count = fn (?string $staffId, object $table): int => $this->asRole('gms_staff', $staffId,
        fn (): int => (int) DB::scalar("SELECT count({$table->col}) FROM {$table->name} WHERE {$table->col} = ?", [$this->case]));

    $seen = [];
    $unseen = [];
    foreach ($tables as $table) {
        if ($count($this->officer, $table) > 0) {
            $seen[] = $table->name;
        }
        if ($count(null, $table) > 0) {
            $unseen[] = $table->name;
        }
    }

    expect(count($tables))->toBeGreaterThanOrEqual(40)
        ->and($seen)->toContain('cases.cases', 'audit.events', 'messaging.information_requests', 'messaging.messages', 'sla.case_clocks', 'cases.resolution_proposals')
        ->and($unseen)->toBe([]);
});

it('writes exactly one full case.state_changed event for each of T2–T22 (domain model §1.8 rule 7)', function () {
    $other = $this->case('GMS-2019-000599', SM_OFFICE_A);
    smForce($other, ['state' => 'investigation']);
    $ref = 0;
    // Each scenario: the state to start from, the steps before, and the
    // transition itself: [actor, action, role, args].
    $scenarios = [
        'T2' => ['registered', [], ['triage', 'start_triage', 'triage_officer', []]],
        'T3' => ['triage', [], ['triage', 'route_case', 'triage_officer', ['office' => SM_OFFICE_B]]],
        'T4' => ['triage', [], ['triage', 'close_early', 'triage_officer', ['reason' => 'out_of_scope', 'closure' => 'redirected']]],
        'T5' => ['assigned', [], ['officer', 'accept_case', 'case_officer', []]],
        'T6' => ['investigation', [], ['officer', 'transfer_case', 'case_officer', ['reason' => 'wrong_office', 'office' => SM_OFFICE_B]]],
        'T7' => ['investigation', [], ['officer', 'request_information', 'case_officer', []]],
        'T8 by staff' => ['investigation', ['request'], ['officer', 'cancel_request', 'case_officer', []]],
        'T8 by the citizen' => ['investigation', ['request'], ['citizen', 'provide_information', null, []]],
        'T9' => ['investigation', [], ['supervisor', 'put_on_hold', 'supervisor', ['reason' => 'court_case']]],
        'T10' => ['on_hold', [], ['supervisor', 'resume_case', 'supervisor', []]],
        'T11' => ['investigation', [], ['officer', 'propose_resolution', 'case_officer', ['reason' => 'remedied']]],
        'T12' => ['investigation', ['propose'], ['supervisor', 'approve_resolution', 'supervisor', ['step_up' => true]]],
        'T13' => ['investigation', ['propose'], ['supervisor', 'return_proposal', 'supervisor', ['reason' => 'needs_evidence']]],
        'T14' => ['resolved', [], ['citizen', 'lodge_appeal', null, []]],
        'T15' => ['resolved', [], ['system', 'close_after_rating', null, []]],
        'T16' => ['closed', [], ['citizen', 'lodge_appeal', null, []]],
        'T17' => ['appeal', ['claim'], ['appellate', 'uphold_appeal', 'appellate_officer', ['reason' => 'new_facts', 'office' => SM_OFFICE_B, 'step_up' => true]]],
        'T18' => ['appeal', ['claim'], ['appellate', 'dismiss_appeal', 'appellate_officer', ['reason' => 'decision_stands', 'step_up' => true]]],
        'T19' => ['investigation', [], ['citizen', 'withdraw_case', null, []]],
        'T20' => ['investigation', ['request', 'overdue'], ['supervisor', 'close_no_response', 'supervisor', []]],
        'T21' => ['investigation', [], ['supervisor', 'merge_case', 'supervisor', ['primary' => $other, 'step_up' => true]]],
        'T22' => ['closed', [], ['supervisor', 'reopen_case', 'supervisor', ['reason' => 'closed_in_error', 'step_up' => true]]],
    ];

    $done = [];
    foreach ($scenarios as $name => [$from, $before, [$actor, $action, $role, $args]]) {
        $case = $this->case('GMS-2019-0006'.str_pad((string) ++$ref, 2, '0', STR_PAD_LEFT), SM_OFFICE_A);
        smForce($case, ['state' => $from] + ($from === 'closed'
            ? ['closure_reason' => $name === 'T16' ? 'redirected' : 'no_response', 'closed_at' => now()]
            : []));
        foreach ($before as $step) {
            match ($step) {
                'request' => expect(smRequestInformation($this->officer, $case))->not->toStartWith('error:'),
                'propose' => expect(smAct($this->officer, $case, 'propose_resolution', 'case_officer', ['reason' => 'remedied']))->toBe('T11'),
                'claim' => smClaim($case, $this->appellate),
                // No channel, so 28 days with no reply (issue #150).
                'overdue' => smOverdue($case),
            };
        }
        $state = smCase($case)->state;
        $count = count(smEvents($case));

        $code = match ($actor) {
            'citizen' => smCitizen($case, $action),
            'system' => smSystem($case, $action),
            default => match ($action) {
                'request_information' => str_starts_with(smRequestInformation($this->officer, $case), 'error:') ? 'error' : 'T7',
                // A hold needs its public reason and review date (issue #154).
                'put_on_hold' => str_starts_with(smHold($this->supervisor, $case, (string) $args['reason']), 'error:') ? 'error' : 'T9',
                default => smAct(test()->{$actor}, $case, $action, (string) $role, $args),
            },
        };

        $events = array_values(array_filter(
            array_slice(smEvents($case), $count),
            fn (object $e): bool => $e->action === 'case.state_changed',
        ));
        expect($code)->toBe(explode(' ', $name)[0], $name)
            ->and($events)->toHaveCount(1, $name);
        $data = json_decode($events[0]->data, true, 512, JSON_THROW_ON_ERROR);
        expect([$data['transition'], $data['action'], $data['from'], $data['to']])
            ->toBe([strtolower($code), $action, $state, smCase($case)->state], $name)
            ->and($events[0]->actor_kind)->toBe(in_array($actor, ['citizen', 'system'], true) ? $actor : 'staff', $name)
            ->and($events[0]->actor_role)->toBe($role, $name)
            ->and($data['reason_code'] ?? null)->toBe($args['reason'] ?? null, $name);
        $done[] = $code;
    }

    expect(array_values(array_unique($done)))->toBe(array_map(fn (int $n): string => "T{$n}", range(2, 22)));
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

it('lets a conflict-of-interest transfer past the cap, and does not count it (SLA §4 rule 4, §9 rule 9)', function () {
    smToInvestigation($this->case);
    $transfer = fn (string $reason, string $office): string => smAct($this->officer, $this->case, 'transfer_case', 'case_officer', ['reason' => $reason, 'office' => $office]);

    expect($transfer('conflict_of_interest', SM_OFFICE_B))->toBe('T6')
        ->and($transfer('wrong_office', SM_OFFICE_C))->toBe('T6')
        ->and($transfer('wrong_office', SM_OFFICE_A))->toBe('T6')
        ->and(smCase($this->case)->transfer_count)->toBe(2)
        ->and($transfer('wrong_office', SM_OFFICE_B))->toBe('error:42501')
        ->and($transfer('conflict_of_interest', SM_OFFICE_B))->toBe('T6')
        ->and($transfer('conflict_of_interest', SM_OFFICE_C))->toBe('T6')
        ->and($transfer('needs_expertise', SM_OFFICE_A))->toBe('error:42501');

    expect(smCase($this->case))
        ->transfer_count->toBe(2)
        ->lead_office_id->toBe(SM_OFFICE_C)
        ->and(array_values(array_filter(array_map(function (object $e): ?string {
            $data = json_decode($e->data, true, 512, JSON_THROW_ON_ERROR);

            return ($data['transition'] ?? null) === 't6' ? $data['reason_code'] : null;
        }, smEvents($this->case)))))
        ->toBe(['conflict_of_interest', 'wrong_office', 'wrong_office', 'conflict_of_interest', 'conflict_of_interest']);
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

it('opens the citizen view with the receipt and PIN after a real T19 or T21 (domain model §1.8 rule 8)', function () {
    $file = fn (string $pin) => app(RegisterCase::class)->handle(new Submission(
        channel: 'web', locale: 'en', description: 'Synthetic complaint about a delayed permit.', descriptionLanguage: 'en',
    ), $pin);
    $withdrawn = $file('492107');
    $merged = $file('583921');
    $primary = $file('615243');

    app(CitizenCaseActions::class)->withdraw($withdrawn->caseId, $withdrawn->proof);
    expect(smAct($this->supervisor, $merged->caseId, 'merge_case', 'supervisor', ['primary' => $primary->caseId, 'step_up' => true]))->toBe('T21');

    $view = function (string $caseId, string $proof): object {
        DB::beginTransaction();
        DB::statement('SET LOCAL ROLE gms_citizen');
        $row = DB::selectOne('SELECT reference, public_stage, closure_reason FROM citizen.case_view(?::uuid, ?)', [$caseId, $proof]);
        DB::statement('RESET ROLE');
        DB::commit();

        return $row;
    };
    $open = app(OpenReceipt::class);
    $afterWithdrawal = $open->handle($withdrawn->receipt->display(), '492107');
    $afterMerge = $open->handle($merged->receipt->display(), '583921');

    expect($afterWithdrawal->outcome)->toBe(ReceiptOutcome::Opened)
        ->and(array_keys($afterWithdrawal->proofs))->toBe([$withdrawn->caseId])
        ->and((array) $view($withdrawn->caseId, $afterWithdrawal->proofs[$withdrawn->caseId]))
        ->toBe(['reference' => $withdrawn->reference, 'public_stage' => 'closed', 'closure_reason' => 'withdrawn'])
        ->and($afterMerge->outcome)->toBe(ReceiptOutcome::Opened)
        ->and(array_keys($afterMerge->proofs))->toBe([$merged->caseId])
        // A merged case shows its primary case's progress (ADR-0017).
        ->and((array) $view($merged->caseId, $afterMerge->proofs[$merged->caseId]))
        ->toBe(['reference' => $merged->reference, 'public_stage' => 'received', 'closure_reason' => null])
        ->and(smCase($merged->caseId)->state)->toBe('closed');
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

it('lets the independent queue start triage, route and close early its own cases (issue #1169)', function () {
    $handler = $this->staff('Queue Triage Sm');
    smAssign($handler, 'independent_queue_handler', 'independent_queue');
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, NULL)', [$handler]);
    $senior = $this->case('GMS-2019-000507', null, 'senior_official');
    $closing = $this->case('GMS-2019-000508', null, 'senior_official');

    // A triage officer cannot see a senior-official case, so nobody could triage it before.
    expect(smAct($this->triage, $senior, 'start_triage', 'triage_officer'))->toBe('error:P0002')
        ->and(smAct($handler, $this->case, 'start_triage', 'independent_queue_handler'))->toBe('error:42501')
        ->and(smAct($handler, $senior, 'start_triage', 'independent_queue_handler'))->toBe('T2')
        ->and(smAct($handler, $senior, 'route_case', 'independent_queue_handler', ['office' => SM_OFFICE_A]))->toBe('T3')
        ->and(smAct($handler, $senior, 'accept_case', 'independent_queue_handler'))->toBe('T5')
        ->and(smAct($handler, $closing, 'close_early', 'independent_queue_handler', ['reason' => 'out_of_scope', 'closure' => 'redirected']))->toBe('T4')
        ->and(smCase($senior)->state)->toBe('investigation')
        ->and(smCase($senior)->lead_office_id)->toBe(SM_OFFICE_A)
        ->and(smCase($closing)->closure_reason)->toBe('redirected');
});

it('lets only the Grievance Office supervisor transfer at the cap (SLA §4 rule 3, issue #1169)', function () {
    $officeSupervisor = $this->staff('Office Supervisor Sm');
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, 'supervisor', 'office', ?, ?, ?)",
        [$officeSupervisor, SM_OFFICE_C, $this->granter, $this->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$officeSupervisor, SM_OFFICE_C]);
    smToInvestigation($this->case);

    expect(smAct($this->officer, $this->case, 'transfer_case', 'case_officer', ['reason' => 'wrong_office', 'office' => SM_OFFICE_B]))->toBe('T6')
        ->and(smAct($this->officer, $this->case, 'transfer_case', 'case_officer', ['reason' => 'wrong_office', 'office' => SM_OFFICE_C]))->toBe('T6')
        // the supervisor of the lead office is not the Grievance Office supervisor
        ->and(smAct($officeSupervisor, $this->case, 'transfer_case', 'supervisor', ['reason' => 'fixed_lead', 'office' => SM_OFFICE_A]))->toBe('error:42501')
        ->and(smAct($this->supervisor, $this->case, 'transfer_case', 'supervisor', ['reason' => 'fixed_lead', 'office' => SM_OFFICE_A]))->toBe('T6')
        ->and(smCase($this->case)->lead_office_id)->toBe(SM_OFFICE_A);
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

it('shows none of a case to the four excluded personas, in any case table, the audit log or search (data model §11 rule 2)', function () {
    smToInvestigation($this->case);
    smRequestInformation($this->officer, $this->case);
    smCitizen($this->case, 'provide_information');
    smAct($this->officer, $this->case, 'propose_resolution', 'case_officer', ['reason' => 'remedied']);

    // Each persona holds a role that sees the case, then is excluded from it.
    // How each exclusion is derived is tested in the parties and declaration tests.
    $personas = [
        'reported official' => [smStaff('Reported Official Sm', ['case_officer'], SM_OFFICE_A), 'reported_official'],
        'their supervisor' => [smStaff('Line Manager Sm', ['supervisor'], SM_OFFICE_A), 'line_manager'],
        'a declarer' => [smStaff('Declarer Sm', ['case_officer'], SM_OFFICE_A), 'declaration'],
        'a regional role on the list' => [smStaff('Regional Sm', ['supervisor']), 'manual'],
    ];

    $tables = DB::select(<<<'SQL'
        WITH t AS MATERIALIZED (
          SELECT c.oid, format('%I.%I', n.nspname, c.relname) AS name, CASE WHEN c.oid = 'cases.cases'::regclass THEN 'id' ELSE 'case_id' END AS col
          FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
          WHERE c.relkind IN ('r', 'p') AND NOT c.relispartition AND n.nspname <> 'information_schema' AND n.nspname !~ '^pg_'
            AND (c.oid = 'cases.cases'::regclass OR EXISTS (
                  SELECT 1 FROM pg_attribute a WHERE a.attrelid = c.oid AND a.attname = 'case_id' AND NOT a.attisdropped))
        )
        SELECT name, col FROM t WHERE has_column_privilege('gms_staff', t.oid, t.col, 'SELECT') ORDER BY 1
        SQL);
    // What $staffId sees of the case: the tables with a row of it, and search hits.
    $sees = fn (string $staffId): array => $this->asRole('gms_staff', $staffId, function () use ($tables): array {
        $seen = array_values(array_filter(array_map(
            fn (object $t): ?string => DB::scalar("SELECT count({$t->col}) FROM {$t->name} WHERE {$t->col} = ?", [$this->case]) > 0 ? $t->name : null,
            $tables,
        )));
        $hits = DB::scalar("SELECT count(*) FROM cases.search_cases('GMS-2019-000501', NULL, NULL, 50) s WHERE s.id = ?", [$this->case]);

        return $hits > 0 ? [...$seen, 'search'] : $seen;
    });

    $before = [];
    foreach ($personas as $name => [$staffId, $source]) {
        $before[$name] = $sees($staffId);
    }
    foreach ($personas as [$staffId, $source]) {
        DB::insert('INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, ?)', [$this->case, $staffId, $source]);
    }
    $after = [];
    foreach ($personas as $name => [$staffId, $source]) {
        $after[$name] = $sees($staffId);
    }

    // Before the exclusion each saw the case, so each check could fail.
    foreach ($before as $name => $seen) {
        expect($seen)->toContain('cases.cases', 'audit.events', 'messaging.messages', 'messaging.information_requests', 'cases.resolution_proposals', 'search');
    }
    expect($after)->toBe(array_fill_keys(array_keys($personas), []))
        ->and($sees($this->officer))->toContain('cases.cases', 'audit.events', 'search');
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
