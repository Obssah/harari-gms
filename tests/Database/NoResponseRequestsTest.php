<?php

use App\Actions\Cases\DecideNoResponseRequest;
use App\Actions\Cases\ListNoResponseRequests;
use App\Actions\Cases\ListQueue;
use App\Actions\Cases\RequestNoResponseClosure;
use App\Actions\Messaging\ListStaffNotices;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\CaseQueue;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Domain\Messaging\StaffNoticeKind;
use App\Models\StaffUser;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| An officer asks to close a case for no response; a supervisor or the
| queue handler approves or declines it (issue #366; Q143). Synthetic
| staff, cases and texts only. The case's lead office is A; it has no
| channel, so its no-reply period is 28 days.
*/

const NRR_OFFICE_A = '00000000-0000-7000-8000-0000000005a1';
const NRR_OFFICE_B = '00000000-0000-7000-8000-0000000005b1';
const NRR_DECLINE = 'Synthetic: the citizen called the office yesterday.';

/** A staff member with one role, scoped to one office or to the region (null). */
function nrrStaff(string $name, string $role, ?string $office = null, bool $independent = false): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $role, $independent ? 'independent_queue' : ($office === null ? 'region' : 'office'), $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, $office]);

    return StaffUser::query()->findOrFail($id);
}

function nrrForce(string $caseId, string $state): void
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update('UPDATE cases.cases SET state = ? WHERE id = ?', [$state, $caseId]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
}

/** A case of office A awaiting the citizen, with an information request opened $age ago. */
function nrrCase(string $reference, string $age = '29 days', string $sensitivity = 'normal'): string
{
    $id = test()->case($reference, NRR_OFFICE_A, $sensitivity);
    nrrForce($id, 'awaiting_citizen');
    $message = (string) DB::scalar(
        "SELECT messaging.append(c, 'staff', ?::uuid, 'case_officer', 'Synthetic: please send the permit number.', 'en', NULL) FROM cases.cases c WHERE c.id = ?",
        [test()->officer->id, $id],
    );
    DB::insert(
        'INSERT INTO messaging.information_requests (case_id, message_id, requested_by, opened_at) VALUES (?, ?, ?, clock_timestamp() - ?::interval)',
        [$id, $message, test()->officer->id, $age],
    );

    return $id;
}

function nrrAsk(StaffUser $user, string $caseId): string
{
    return (new RequestNoResponseClosure)->handle($user, $caseId, '192.0.2.41');
}

function nrrState(string $caseId): string
{
    return (string) DB::scalar('SELECT state FROM cases.cases WHERE id = ?', [$caseId]);
}

/** @return array<string, mixed> */
function nrrRow(string $requestId): array
{
    return (array) DB::selectOne(
        'SELECT decision, decided_by, decline_reason, decided_at IS NOT NULL AS decided FROM cases.no_response_requests WHERE id = ?',
        [$requestId],
    );
}

/** The SQLSTATE $sql raises as $user, or null. */
function nrrCode(StaffUser $user, string $sql, array $bindings): ?string
{
    return test()->asRole('gms_staff', $user->id, function () use ($sql, $bindings): ?string {
        try {
            DB::scalar($sql, $bindings);
        } catch (QueryException $e) {
            return $e->getCode();
        }

        return null;
    });
}

/** @return list<string> the case ids of $user's approvals waiting */
function nrrWaiting(StaffUser $user): array
{
    $items = test()->asRole('gms_staff', $user->id, fn () => (new ListStaffNotices)->handle($user)['items']);

    return array_values(array_map(
        fn (array $item): ?string => $item['case_id'],
        array_filter($items, fn (array $item): bool => $item['kind'] === StaffNoticeKind::ApprovalWaiting),
    ));
}

/** @return list<string> the references in $user's Approvals tab */
function nrrApprovals(StaffUser $user): array
{
    return test()->asRole('gms_staff', $user->id, fn () => array_map(
        fn (array $row): string => $row['reference'],
        (new ListQueue)->handle($user, CaseQueue::Approvals),
    ));
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Nrr');
    $this->approver = $this->staff('Approver Nrr');
    $this->officer = nrrStaff('Officer Nrr', 'case_officer', NRR_OFFICE_A);
    $this->supervisor = nrrStaff('Supervisor Nrr', 'supervisor');
    $this->case = nrrCase('GMS-2019-001501');
});

it('records an officer\'s request, audited, and leaves the case awaiting the citizen', function () {
    expect($this->asRole('gms_staff', null, fn () => nrrAsk($this->officer, $this->case)))->toBeString();

    $request = nrrAsk($this->officer, $this->case);

    expect((array) DB::selectOne('SELECT case_id, requested_by, decision FROM cases.no_response_requests WHERE id = ?', [$request]))
        ->toBe(['case_id' => $this->case, 'requested_by' => $this->officer->id, 'decision' => null])
        ->and(nrrState($this->case))->toBe('awaiting_citizen')
        ->and(DB::selectOne(
            "SELECT actor_ref, actor_role, subject, data::text AS data, host(source_ip) AS ip FROM audit.events WHERE case_id = ? AND action = 'no_response.requested'",
            [$this->case],
        ))
        ->actor_ref->toBe($this->officer->id)->actor_role->toBe('case_officer')->subject->toBe("cases.no_response_requests:{$request}")
        ->data->toBe('{}')->ip->toBe('192.0.2.41');
});

it('waits for the no-reply period', function () {
    $early = nrrCase('GMS-2019-001502', '27 days');

    expect(fn () => nrrAsk($this->officer, $early))->toThrow(TransitionNotAllowed::class)
        ->and(DB::scalar('SELECT count(*) FROM cases.no_response_requests'))->toBe(0);
});

it('lets only a case officer who sees a case awaiting the citizen ask, once at a time', function () {
    $outsider = nrrStaff('Outsider Nrr', 'case_officer', NRR_OFFICE_B);
    $investigated = nrrCase('GMS-2019-001503');
    nrrForce($investigated, 'investigation');

    expect(fn () => nrrAsk($this->supervisor, $this->case))->toThrow(TransitionRefused::class)
        ->and(fn () => nrrAsk($outsider, $this->case))->toThrow(CaseNotFound::class)
        ->and(fn () => nrrAsk($this->officer, $investigated))->toThrow(TransitionNotAllowed::class)
        ->and(nrrCode($this->supervisor, 'SELECT cases.request_no_response_closure(?::uuid, NULL)', [$this->case]))->toBe('42501');

    nrrAsk($this->officer, $this->case);
    $colleague = nrrStaff('Colleague Nrr', 'case_officer', NRR_OFFICE_A);
    expect(fn () => nrrAsk($colleague, $this->case))->toThrow(TransitionNotAllowed::class)
        ->and(DB::scalar('SELECT count(*) FROM cases.no_response_requests WHERE case_id = ?', [$this->case]))->toBe(1);
});

it('closes the case for no response when a supervisor approves', function () {
    $request = nrrAsk($this->officer, $this->case);
    $this->asRole('gms_staff', null, fn () => (new DecideNoResponseRequest)->approve($this->supervisor, $request));
    expect(nrrState($this->case))->toBe('awaiting_citizen');

    (new DecideNoResponseRequest)->approve($this->supervisor, $request, '192.0.2.42');

    expect(DB::selectOne('SELECT state, closure_reason FROM cases.cases WHERE id = ?', [$this->case]))
        ->state->toBe('closed')->closure_reason->toBe('no_response')
        ->and(nrrRow($request))->toBe(['decision' => 'approved', 'decided_by' => $this->supervisor->id, 'decline_reason' => null, 'decided' => true])
        ->and(DB::scalar("SELECT count(*) FROM audit.events WHERE case_id = ? AND action = 'case.state_changed' AND actor_role = 'supervisor'", [$this->case]))->toBe(1)
        ->and(DB::selectOne(
            "SELECT actor_ref, actor_role, subject, host(source_ip) AS ip FROM audit.events WHERE case_id = ? AND action = 'no_response.request_approved'",
            [$this->case],
        ))
        ->actor_ref->toBe($this->supervisor->id)->actor_role->toBe('supervisor')->subject->toBe("cases.no_response_requests:{$request}")->ip->toBe('192.0.2.42');
});

it('is not approved once a shutdown has moved the period on', function () {
    $request = nrrAsk($this->officer, $this->case);
    $head = $this->staff('Head Nrr');
    // The time is read once, so the grant's five minutes hold.
    $from = (string) DB::scalar("SELECT (clock_timestamp() - interval '5 days')::text");
    DB::insert(
        "WITH g AS (INSERT INTO access.step_up_grants (staff_user_id, action, granted_at, expires_at)
                    VALUES (?, 'sla.shutdown_declare', ?::timestamptz, ?::timestamptz + interval '5 minutes') RETURNING id)
         INSERT INTO sla.shutdown_declarations (kind, declared_by, declared_at, started_at, reason, public_note_key, declare_step_up_id)
         SELECT 'internet', ?, ?::timestamptz, ?::timestamptz, 'Synthetic: mobile internet is off.', 'sla.shutdown.internet', g.id FROM g",
        [$head, $from, $from, $head, $from, $from],
    );

    expect(fn () => (new DecideNoResponseRequest)->approve($this->supervisor, $request))->toThrow(TransitionNotAllowed::class)
        ->and(nrrRow($request)['decision'])->toBeNull()
        ->and(nrrState($this->case))->toBe('awaiting_citizen');
});

it('records a declined request with its reason, and the case still awaits the citizen', function () {
    $request = nrrAsk($this->officer, $this->case);
    $decide = new DecideNoResponseRequest;

    expect(fn () => $decide->decline($this->supervisor, $request, str_repeat('a', 9)))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $decide->decline($this->supervisor, $request, str_repeat('a', 2001)))->toThrow(InvalidArgumentException::class)
        ->and(nrrCode($this->supervisor, 'SELECT cases.decide_no_response_request(?::uuid, false, NULL, NULL)', [$request]))->toBe('22023')
        ->and(nrrCode($this->supervisor, 'SELECT cases.decide_no_response_request(?::uuid, NULL, NULL, NULL)', [$request]))->toBe('22023');

    $this->asRole('gms_staff', null, fn () => $decide->decline($this->supervisor, $request, NRR_DECLINE));
    expect(nrrRow($request)['decision'])->toBeNull();

    $decide->decline($this->supervisor, $request, "  \n".NRR_DECLINE.' ', '192.0.2.43');

    expect(nrrRow($request))->toBe(['decision' => 'declined', 'decided_by' => $this->supervisor->id, 'decline_reason' => NRR_DECLINE, 'decided' => true])
        ->and(nrrState($this->case))->toBe('awaiting_citizen')
        ->and(DB::selectOne("SELECT actor_ref, subject, data::text AS data, host(source_ip) AS ip FROM audit.events WHERE case_id = ? AND action = 'no_response.request_declined'", [$this->case]))
        ->actor_ref->toBe($this->supervisor->id)->subject->toBe("cases.no_response_requests:{$request}")->data->toBe('{}')->ip->toBe('192.0.2.43');

    // A new request may follow a declined one.
    expect(nrrAsk($this->officer, $this->case))->toBeString();
});

it('takes a decline reason of 10 to 2000 characters', function () {
    $decide = new DecideNoResponseRequest;

    $request = nrrAsk($this->officer, $this->case);
    $decide->decline($this->supervisor, $request, str_repeat('a', 10));
    expect(nrrRow($request)['decline_reason'])->toBe(str_repeat('a', 10));

    $request = nrrAsk($this->officer, $this->case);
    $decide->decline($this->supervisor, $request, str_repeat('b', 2000));
    expect(nrrRow($request)['decline_reason'])->toBe(str_repeat('b', 2000));
});

it('is decided once, by a supervisor who sees the case and did not ask', function () {
    $request = nrrAsk($this->officer, $this->case);
    $decide = new DecideNoResponseRequest;
    $outsider = nrrStaff('Outsider Supervisor Nrr', 'supervisor', NRR_OFFICE_B);
    $head = nrrStaff('Head Nrr', 'office_head', NRR_OFFICE_A);

    expect(fn () => $decide->approve($this->officer, $request))->toThrow(TransitionRefused::class)
        ->and(fn () => $decide->approve($head, $request))->toThrow(TransitionRefused::class)
        ->and(fn () => $decide->decline($head, $request, NRR_DECLINE))->toThrow(TransitionRefused::class)
        ->and(fn () => $decide->approve($outsider, $request))->toThrow(CaseNotFound::class)
        ->and(fn () => $decide->decline($outsider, $request, NRR_DECLINE))->toThrow(CaseNotFound::class)
        ->and(fn () => $decide->approve($this->supervisor, '00000000-0000-7000-8000-000000000999'))->toThrow(CaseNotFound::class)
        ->and(nrrCode($head, 'SELECT cases.decide_no_response_request(?::uuid, true, NULL, NULL)', [$request]))->toBe('42501')
        ->and(nrrRow($request)['decision'])->toBeNull();

    $decide->decline($this->supervisor, $request, NRR_DECLINE);
    $other = nrrStaff('Second Supervisor Nrr', 'supervisor');
    expect(fn () => $decide->approve($other, $request))->toThrow(TransitionNotAllowed::class)
        ->and(fn () => $decide->decline($this->supervisor, $request, NRR_DECLINE))->toThrow(TransitionNotAllowed::class)
        ->and(nrrRow($request)['decision'])->toBe('declined');
});

it('is never decided by the person who asked', function () {
    $both = nrrStaff('Officer Supervisor Nrr', 'case_officer', NRR_OFFICE_A);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, 'supervisor', 'region', ?, ?)",
        [$both->id, $this->granter, $this->approver],
    );
    $request = nrrAsk($both, $this->case);

    expect(fn () => (new DecideNoResponseRequest)->approve($both, $request))->toThrow(TransitionRefused::class)
        ->and(nrrCode($both, 'SELECT cases.decide_no_response_request(?::uuid, false, ?, NULL)', [$request, NRR_DECLINE]))->toBe('42501')
        ->and(nrrRow($request)['decision'])->toBeNull();

    (new DecideNoResponseRequest)->approve($this->supervisor, $request);
    expect(nrrState($this->case))->toBe('closed');
});

it('lets the queue handler decide on a senior-official case', function () {
    $handler = nrrStaff('Queue Handler Nrr', 'independent_queue_handler', independent: true);
    $officer = nrrStaff('Senior Officer Nrr', 'case_officer', independent: true);
    $senior = nrrCase('GMS-2019-001504', sensitivity: 'senior_official');

    $request = nrrAsk($officer, $senior);
    (new DecideNoResponseRequest)->approve($handler, $request);

    expect(nrrState($senior))->toBe('closed')
        ->and(DB::scalar("SELECT actor_role FROM audit.events WHERE case_id = ? AND action = 'no_response.request_approved'", [$senior]))->toBe('independent_queue_handler');
});

it('lapses when the case leaves awaiting_citizen first, and only then', function () {
    $request = nrrAsk($this->officer, $this->case);
    $declined = nrrCase('GMS-2019-001505');
    (new DecideNoResponseRequest)->decline($this->supervisor, nrrAsk($this->officer, $declined), NRR_DECLINE);
    $other = nrrCase('GMS-2019-001506');
    nrrForce($other, 'investigation');
    DB::insert('INSERT INTO cases.no_response_requests (case_id, requested_by) VALUES (?, ?)', [$other, $this->officer->id]);

    nrrForce($this->case, 'investigation');
    nrrForce($declined, 'investigation');
    nrrForce($other, 'on_hold');

    expect(nrrRow($request))->toBe(['decision' => 'lapsed', 'decided_by' => null, 'decline_reason' => null, 'decided' => true])
        ->and(fn () => (new DecideNoResponseRequest)->approve($this->supervisor, $request))->toThrow(TransitionNotAllowed::class)
        ->and(DB::scalar('SELECT decision FROM cases.no_response_requests WHERE case_id = ?', [$declined]))->toBe('declined')
        ->and(DB::scalar('SELECT decision FROM cases.no_response_requests WHERE case_id = ?', [$other]))->toBeNull();
});

it('wipes the decline reason at the tombstone', function () {
    $request = nrrAsk($this->officer, $this->case);
    (new DecideNoResponseRequest)->decline($this->supervisor, $request, NRR_DECLINE);
    $kept = nrrCase('GMS-2019-001507');
    $keptRequest = nrrAsk($this->officer, $kept);
    (new DecideNoResponseRequest)->decline($this->supervisor, $keptRequest, NRR_DECLINE);

    DB::update('UPDATE cases.cases SET tombstoned_at = now() WHERE id = ?', [$this->case]);

    expect(nrrRow($request))->decline_reason->toBeNull()->decision->toBe('declined')
        ->and(nrrRow($keptRequest)['decline_reason'])->toBe(NRR_DECLINE);
});

it('guards the table: never deleted, the request fixed, decided once', function () {
    $request = nrrAsk($this->officer, $this->case);
    $refused = function (string $sql, array $bindings = []): bool {
        try {
            DB::transaction(fn () => DB::update($sql, $bindings));
        } catch (QueryException $e) {
            return $e->getCode() === '55000';
        }

        return false;
    };

    expect($refused('DELETE FROM cases.no_response_requests WHERE id = ?', [$request]))->toBeTrue()
        ->and($refused('UPDATE cases.no_response_requests SET requested_by = ? WHERE id = ?', [$this->supervisor->id, $request]))->toBeTrue()
        ->and($refused('UPDATE cases.no_response_requests SET requested_at = requested_at - interval \'1 hour\' WHERE id = ?', [$request]))->toBeTrue()
        ->and($refused('UPDATE cases.no_response_requests SET case_id = ? WHERE id = ?', [nrrCase('GMS-2019-001508'), $request]))->toBeTrue();

    (new DecideNoResponseRequest)->decline($this->supervisor, $request, NRR_DECLINE);

    expect($refused("UPDATE cases.no_response_requests SET decision = 'approved' WHERE id = ?", [$request]))->toBeTrue()
        ->and($refused('UPDATE cases.no_response_requests SET decided_by = ? WHERE id = ?', [$this->officer->id, $request]))->toBeTrue()
        ->and($refused('UPDATE cases.no_response_requests SET decided_at = decided_at + interval \'1 hour\' WHERE id = ?', [$request]))->toBeTrue()
        ->and($refused("UPDATE cases.no_response_requests SET decline_reason = 'Synthetic: another decline reason.' WHERE id = ?", [$request]))->toBeTrue()
        ->and($refused('UPDATE cases.no_response_requests SET decline_reason = NULL WHERE id = ?', [$request]))->toBeFalse();
});

it('holds its rules in the table too', function () {
    $insert = function (array $columns): ?string {
        $columns += ['case_id' => test()->case, 'requested_by' => test()->officer->id, 'requested_at' => now()->subMinute()];
        try {
            DB::transaction(fn () => DB::insert(
                'INSERT INTO cases.no_response_requests ('.implode(', ', array_keys($columns)).') VALUES ('.implode(', ', array_fill(0, count($columns), '?')).')',
                array_values($columns),
            ));
        } catch (QueryException $e) {
            return $e->getCode();
        }

        return null;
    };
    $sup = test()->supervisor->id;

    expect($insert(['decision' => 'approved', 'decided_by' => $sup]))->toBe('23514')
        ->and($insert(['decision' => 'other', 'decided_at' => now()]))->toBe('23514')
        ->and($insert(['decision' => 'lapsed', 'decided_by' => $sup, 'decided_at' => now()]))->toBe('23514')
        ->and($insert(['decision' => 'declined', 'decided_at' => now()]))->toBe('23514')
        ->and($insert(['decision' => 'declined', 'decided_by' => $sup, 'decided_at' => now()->subYear()]))->toBe('23514')
        ->and($insert(['decision' => 'approved', 'decided_by' => $sup, 'decided_at' => now(), 'decline_reason' => NRR_DECLINE]))->toBe('23514')
        ->and($insert(['decision' => 'declined', 'decided_by' => $sup, 'decided_at' => now(), 'decline_reason' => 'Too short']))->toBe('23514')
        ->and($insert(['decision' => 'declined', 'decided_by' => $sup, 'decided_at' => now(), 'decline_reason' => NRR_DECLINE]))->toBeNull()
        ->and($insert(['decision' => 'lapsed', 'decided_at' => now()]))->toBeNull()
        ->and($insert([]))->toBeNull()
        ->and($insert([]))->toBe('23505');
});

it('lists a case\'s requests for those who see it', function () {
    $outsider = nrrStaff('Outsider Nrr', 'case_officer', NRR_OFFICE_B);
    $first = nrrAsk($this->officer, $this->case);
    (new DecideNoResponseRequest)->decline($this->supervisor, $first, NRR_DECLINE);
    $second = nrrAsk($this->officer, $this->case);

    $rows = $this->asRole('gms_staff', null, fn () => (new ListNoResponseRequests)->handle($this->supervisor, $this->case));

    expect(array_column($rows, 'id'))->toBe([$first, $second])
        ->and($rows[0])->toMatchArray([
            'requested_by' => $this->officer->id, 'requested_by_name' => 'Officer Nrr', 'decision' => 'declined',
            'decided_by' => $this->supervisor->id, 'decided_by_name' => 'Supervisor Nrr', 'decline_reason' => NRR_DECLINE,
        ])
        ->and($rows[1])->toMatchArray(['decision' => null, 'decided_by' => null, 'decided_by_name' => null, 'decline_reason' => null])
        ->and(fn () => $this->asRole('gms_staff', null, fn () => (new ListNoResponseRequests)->handle($outsider, $this->case)))->toThrow(CaseNotFound::class)
        ->and($this->asRole('gms_staff', $outsider->id, fn () => DB::scalar('SELECT count(*) FROM cases.no_response_requests')))->toBe(0);
});

it('shows a waiting request in the Approvals tab and as an approval waiting, never to the asker', function () {
    $head = nrrStaff('Head Nrr', 'office_head', NRR_OFFICE_A);
    $both = nrrStaff('Officer Supervisor Nrr', 'case_officer', NRR_OFFICE_A);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, 'supervisor', 'region', ?, ?)",
        [$both->id, $this->granter, $this->approver],
    );
    $mine = nrrCase('GMS-2019-001509');
    nrrAsk($this->officer, $this->case);
    $minesRequest = nrrAsk($both, $mine);
    $decided = nrrCase('GMS-2019-001510');
    (new DecideNoResponseRequest)->decline($this->supervisor, nrrAsk($this->officer, $decided), NRR_DECLINE);

    expect(nrrApprovals($this->supervisor))->toEqualCanonicalizing(['GMS-2019-001501', 'GMS-2019-001509'])
        ->and(nrrApprovals($both))->toBe(['GMS-2019-001501'])
        ->and(nrrApprovals($head))->toBe([])
        ->and(nrrWaiting($this->supervisor))->toEqualCanonicalizing([$this->case, $mine])
        ->and(nrrWaiting($both))->toBe([$this->case])
        ->and(nrrWaiting($head))->toBe([])
        ->and(nrrWaiting($this->officer))->toBe([]);

    // Once decided it is no longer waiting.
    (new DecideNoResponseRequest)->approve($this->supervisor, $minesRequest);
    expect(nrrApprovals($this->supervisor))->toBe(['GMS-2019-001501'])
        ->and(nrrWaiting($this->supervisor))->toBe([$this->case]);
});

it('shows the queue handler a waiting request only on a senior-official case', function () {
    $handler = nrrStaff('Queue Handler Nrr', 'independent_queue_handler', independent: true);
    $senior = nrrCase('GMS-2019-001511', sensitivity: 'senior_official');
    nrrAsk(nrrStaff('Senior Officer Nrr', 'case_officer', independent: true), $senior);
    nrrAsk($this->officer, $this->case);

    // The handler sees the ordinary case too, but cannot close it.
    expect($this->asRole('gms_staff', $handler->id, fn () => DB::scalar('SELECT count(*) FROM cases.cases WHERE id = ?', [$this->case])))->toBe(1)
        ->and(nrrWaiting($handler))->toBe([$senior])
        ->and(nrrWaiting($this->supervisor))->toBe([$this->case]);
});
