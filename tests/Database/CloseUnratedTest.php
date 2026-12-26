<?php

use App\Actions\Cases\CloseUnratedCases;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| T15 when the rating window ends, and the citizen's notice of a transfer
| for a conflict of interest (issue #1171; workflow-checklist.md
| differences 1 and 3; domain-model.md §1.3 T6, T15; sla-escalation.md
| §1.2, §4 rule 5). Synthetic cases only; every test is rolled back.
*/

const UNR_OFFICE_A = '00000000-0000-7000-8000-0000000005a1';
const UNR_OFFICE_B = '00000000-0000-7000-8000-0000000005b1';

/** A case of office A put straight into $state, $ago (an SQL interval) ago. */
function unrCase(string $reference, string $state, string $ago): string
{
    $case = test()->case($reference, UNR_OFFICE_A);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update('UPDATE cases.cases SET state = ?, state_changed_at = clock_timestamp() - ?::interval WHERE id = ?', [$state, $ago, $case]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");

    return $case;
}

/** The closing run as $role: the count closed, or "SQLSTATE x". */
function unrClose(string $role = 'gms_worker'): mixed
{
    DB::beginTransaction();
    try {
        DB::statement('SET LOCAL ROLE '.$role);
        $closed = DB::scalar('SELECT cases.close_unrated_cases()');
        DB::statement('RESET ROLE');
        DB::commit();

        return $closed;
    } catch (QueryException $e) {
        DB::rollBack();

        return 'SQLSTATE '.$e->getCode();
    }
}

/** @return array{state: string, closure: ?string} */
function unrState(string $case): array
{
    $row = DB::selectOne('SELECT state, closure_reason FROM cases.cases WHERE id = ?', [$case]);

    return ['state' => $row->state, 'closure' => $row->closure_reason];
}

/** A staff member with $role over the whole region. */
function unrStaff(string $name, string $role): string
{
    $id = test()->staff($name);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
        [$id, $role, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, NULL)', [$id]);

    return $id;
}

/** One staff transition as gms_staff: the transition code. */
function unrAct(string $staffId, string $case, string $action, string $role, ?string $reason = null, ?string $office = null): string
{
    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_staff');
    DB::select("SELECT set_config('app.staff_id', ?, true)", [$staffId]);
    $code = (string) DB::scalar(
        'SELECT cases.staff_transition(?::uuid, ?, ?, ?, NULL, ?::uuid, NULL, NULL)',
        [$case, $action, $role, $reason, $office],
    );
    DB::statement('RESET ROLE');
    DB::select("SELECT set_config('app.staff_id', '', true)");
    DB::commit();

    return $code;
}

/** The case's queued notice events, oldest first. @return list<string> */
function unrNotices(string $case): array
{
    return array_map(fn (object $r): string => $r->events, DB::select(
        "SELECT array_to_string(events, ',') AS events FROM messaging.notification_outbox WHERE case_id = ? ORDER BY created_at, id",
        [$case],
    ));
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Unr');
    $this->approver = $this->staff('Approver Unr');
});

it('closes a resolved case once its rating window has ended, and none still inside it (T15)', function () {
    $ended = unrCase('GMS-2019-UNR001', 'resolved', '60 days');
    $open = unrCase('GMS-2019-UNR002', 'resolved', '1 day');
    $poor = unrCase('GMS-2019-UNR003', 'resolved', '60 days');
    DB::insert('INSERT INTO cases.ratings (case_id, score) VALUES (?, 1)', [$poor]);
    $appealed = unrCase('GMS-2019-UNR004', 'appeal', '60 days');

    expect(unrClose())->toBe(2)
        ->and(unrState($ended))->toBe(['state' => 'closed', 'closure' => 'resolved'])
        ->and(unrState($poor))->toBe(['state' => 'closed', 'closure' => 'resolved'])
        ->and(unrState($open))->toBe(['state' => 'resolved', 'closure' => null])
        ->and(unrState($appealed))->toBe(['state' => 'appeal', 'closure' => null])
        ->and(array_map(fn (object $e): string => "{$e->actor_kind} {$e->data}", DB::select(
            "SELECT actor_kind, data->>'transition' AS data FROM audit.events WHERE case_id = ? AND action = 'case.state_changed'",
            [$ended],
        )))->toBe(['system t15'])
        ->and(unrClose())->toBe(0);
});

it('waits for the rating window clock, which counts shutdown pauses', function () {
    $case = unrCase('GMS-2019-UNR005', 'resolved', '60 days');
    DB::statement('ALTER TABLE sla.case_clocks DISABLE TRIGGER guard_clock');
    DB::update(
        "UPDATE sla.case_clocks SET original_due_at = clock_timestamp() + interval '2 days', due_at = clock_timestamp() + interval '2 days'
          WHERE case_id = ? AND kind = 'rating_window' AND stopped_at IS NULL",
        [$case],
    );
    DB::statement('ALTER TABLE sla.case_clocks ENABLE TRIGGER guard_clock');

    expect(unrClose())->toBe(0)
        ->and(unrState($case)['state'])->toBe('resolved');
});

it('closes nothing while a shutdown is open', function () {
    $case = unrCase('GMS-2019-UNR006', 'resolved', '60 days');
    $head = $this->staff('Head Unr');
    DB::insert(
        "WITH g AS (INSERT INTO access.step_up_grants (staff_user_id, action, granted_at, expires_at)
                    VALUES (?, 'sla.shutdown_declare', now(), now() + interval '5 minutes') RETURNING id)
         INSERT INTO sla.shutdown_declarations (kind, declared_by, started_at, reason, public_note_key, declare_step_up_id)
         SELECT 'internet', ?, now(), 'Synthetic: mobile internet is off.', 'sla.shutdown.internet', g.id FROM g",
        [$head, $head],
    );

    expect(unrClose())->toBe(0)
        ->and(unrState($case)['state'])->toBe('resolved');
});

it('is for the worker only', function (string $role) {
    unrCase('GMS-2019-UNR007', 'resolved', '60 days');

    expect(unrClose($role))->toBe('SQLSTATE 42501');
})->with(['gms_staff', 'gms_citizen', 'gms_report']);

it('runs from the command and the action, as the worker', function () {
    unrCase('GMS-2019-UNR008', 'resolved', '60 days');

    $this->artisan('gms:close-unrated')
        ->expectsOutputToContain('Closed 1 case(s) whose rating window ended.')
        ->assertSuccessful();

    expect($this->asRole('gms_worker', null, fn () => app(CloseUnratedCases::class)->handle()))->toBe(0);
});

it('tells the citizen of a transfer for a conflict of interest, as of any other (SLA §4 rule 5)', function () {
    $triage = unrStaff('Triage Unr', 'triage_officer');
    $officer = unrStaff('Officer Unr', 'case_officer');
    $assigned = $this->case('GMS-2019-UNR009', null);
    $investigating = $this->case('GMS-2019-UNR010', null);
    $counted = $this->case('GMS-2019-UNR011', null);
    foreach ([$assigned, $investigating, $counted] as $case) {
        unrAct($triage, $case, 'start_triage', 'triage_officer');
        unrAct($triage, $case, 'route_case', 'triage_officer', office: UNR_OFFICE_A);
    }
    unrAct($officer, $investigating, 'accept_case', 'case_officer');
    foreach ([$assigned, $investigating, $counted] as $case) {
        DB::insert("INSERT INTO messaging.notice_preferences (case_id, channels) VALUES (?, '{push}')", [$case]);
    }

    expect(unrAct($officer, $assigned, 'transfer_case', 'case_officer', 'conflict_of_interest', UNR_OFFICE_B))->toBe('T6')
        ->and(unrAct($officer, $investigating, 'transfer_case', 'case_officer', 'conflict_of_interest', UNR_OFFICE_B))->toBe('T6')
        ->and(unrAct($officer, $counted, 'transfer_case', 'case_officer', 'wrong_office', UNR_OFFICE_B))->toBe('T6')
        ->and((int) DB::scalar('SELECT transfer_count FROM cases.cases WHERE id = ?', [$assigned]))->toBe(0)
        ->and(unrNotices($assigned))->toBe(['t6'])
        ->and(unrNotices($investigating))->toBe(['t6'])
        ->and(unrNotices($counted))->toBe(['t6']);
});
