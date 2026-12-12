<?php

use App\Actions\Cases\DecideHoldRequest;
use App\Actions\Cases\ListHoldRequests;
use App\Actions\Cases\ListQueue;
use App\Actions\Cases\PutOnHold;
use App\Actions\Cases\RequestHold;
use App\Actions\Cases\TransitionCase;
use App\Actions\Messaging\ListStaffNotices;
use App\Domain\Cases\CaseAction;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\CaseQueue;
use App\Domain\Cases\HoldReason;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Domain\Messaging\StaffNoticeKind;
use App\Models\StaffUser;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| An officer asks for a hold; a supervisor or the queue handler approves
| or declines it (issue #364; Q142). Synthetic staff, cases and texts
| only. The case's lead office is A; the supervisors see the region.
*/

const HRQ_OFFICE_A = '00000000-0000-7000-8000-0000000005a1';
const HRQ_OFFICE_B = '00000000-0000-7000-8000-0000000005b1';
const HRQ_REASON = 'Synthetic: a court is hearing the same matter.';
const HRQ_DECLINE = 'Synthetic: the court case is about another plot of land.';

/** A staff member with one role, scoped to one office or to the region (null). */
function hrqStaff(string $name, string $role, ?string $office = null, bool $independent = false): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $role, $independent ? 'independent_queue' : ($office === null ? 'region' : 'office'), $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, $office]);

    return StaffUser::query()->findOrFail($id);
}

/** A case of office A in $state. */
function hrqCase(string $reference, string $state = 'investigation', string $sensitivity = 'normal'): string
{
    $id = test()->case($reference, HRQ_OFFICE_A, $sensitivity);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update('UPDATE cases.cases SET state = ? WHERE id = ?', [$state, $id]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");

    return $id;
}

/** The local date (Africa/Addis_Ababa) $days from today. */
function hrqDay(int $days): CarbonImmutable
{
    return CarbonImmutable::now('Africa/Addis_Ababa')->startOfDay()->addDays($days);
}

function hrqAsk(StaffUser $user, string $caseId, int $days = 14, ?string $reason = HRQ_REASON, string $language = 'am'): string
{
    return (new RequestHold)->handle($user, $caseId, HoldReason::CourtCase, (string) $reason, $language, hrqDay($days), '192.0.2.31');
}

function hrqState(string $caseId): string
{
    return (string) DB::scalar('SELECT state FROM cases.cases WHERE id = ?', [$caseId]);
}

/** @return array<string, mixed> */
function hrqRow(string $requestId): array
{
    return (array) DB::selectOne(
        'SELECT public_reason, decision, decided_by, decline_reason, hold_id, decided_at IS NOT NULL AS decided FROM cases.hold_requests WHERE id = ?',
        [$requestId],
    );
}

/** The SQLSTATE $sql raises as $user, or null. */
function hrqCode(StaffUser $user, string $sql, array $bindings): ?string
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
function hrqWaiting(StaffUser $user): array
{
    $items = test()->asRole('gms_staff', $user->id, fn () => (new ListStaffNotices)->handle($user)['items']);

    return array_values(array_map(
        fn (array $item): ?string => $item['case_id'],
        array_filter($items, fn (array $item): bool => $item['kind'] === StaffNoticeKind::ApprovalWaiting),
    ));
}

/** @return list<string> the references in $user's Approvals tab */
function hrqApprovals(StaffUser $user): array
{
    return test()->asRole('gms_staff', $user->id, fn () => array_map(
        fn (array $row): string => $row['reference'],
        (new ListQueue)->handle($user, CaseQueue::Approvals),
    ));
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Hrq');
    $this->approver = $this->staff('Approver Hrq');
    $this->officer = hrqStaff('Officer Hrq', 'case_officer', HRQ_OFFICE_A);
    $this->supervisor = hrqStaff('Supervisor Hrq', 'supervisor');
    $this->case = hrqCase('GMS-2019-001401');
});

it('records an officer\'s request, audited, and leaves the case in investigation', function () {
    expect($this->asRole('gms_staff', null, fn () => hrqAsk($this->officer, $this->case)))->toBeString();

    $request = hrqAsk($this->officer, $this->case);

    $row = DB::selectOne(
        'SELECT case_id, reason_code, public_reason, language, review_on::text AS review_on, requested_by, decision FROM cases.hold_requests WHERE id = ?',
        [$request],
    );
    expect((array) $row)->toBe([
        'case_id' => $this->case, 'reason_code' => 'court_case', 'public_reason' => HRQ_REASON, 'language' => 'am',
        'review_on' => hrqDay(14)->toDateString(), 'requested_by' => $this->officer->id, 'decision' => null,
    ])
        ->and(hrqState($this->case))->toBe('investigation')
        ->and(DB::scalar('SELECT count(*) FROM messaging.messages WHERE case_id = ?', [$this->case]))->toBe(0);

    $event = DB::selectOne(
        "SELECT actor_ref, actor_role, subject, data::text AS data, host(source_ip) AS ip FROM audit.events WHERE case_id = ? AND action = 'hold.requested'",
        [$this->case],
    );
    expect($event)
        ->actor_ref->toBe($this->officer->id)->actor_role->toBe('case_officer')->subject->toBe("cases.hold_requests:{$request}")->ip->toBe('192.0.2.31')
        ->and(json_decode($event->data, true))->toEqualCanonicalizing(['reason_code' => 'court_case', 'review_on' => hrqDay(14)->toDateString()]);
});

it('trims the public reason', function () {
    $request = hrqAsk($this->officer, $this->case, reason: "  \n".HRQ_REASON."\t ");

    expect(hrqRow($request)['public_reason'])->toBe(HRQ_REASON);
});

it('checks the request as a hold is checked', function (int $days, ?string $reason, string $language, bool $taken) {
    $ask = fn () => hrqAsk($this->officer, $this->case, $days, $reason, $language);

    if ($taken) {
        expect($ask())->toBeString();
    } else {
        expect($ask)->toThrow(InvalidArgumentException::class)
            ->and(DB::scalar('SELECT count(*) FROM cases.hold_requests'))->toBe(0);
    }
})->with([
    'today' => [0, HRQ_REASON, 'en', false],
    'tomorrow' => [1, HRQ_REASON, 'en', true],
    '30 days' => [30, HRQ_REASON, 'en', true],
    '31 days' => [31, HRQ_REASON, 'en', false],
    'no reason' => [10, null, 'en', false],
    'a blank reason' => [10, " \n\t", 'en', false],
    '4000 characters' => [10, str_repeat('a', 4000), 'en', true],
    '4001 characters' => [10, str_repeat('a', 4001), 'en', false],
    'an unknown language' => [10, HRQ_REASON, 'xx', false],
    'Harari' => [10, HRQ_REASON, 'har', true],
    'undetermined' => [10, HRQ_REASON, 'und', true],
]);

it('refuses a request without a reason code or review date, as such', function () {
    expect(hrqCode($this->officer, 'SELECT cases.request_hold(?::uuid, NULL, ?, ?, ?::date, NULL)', [$this->case, HRQ_REASON, 'en', hrqDay(10)->toDateString()]))->toBe('22023')
        ->and(hrqCode($this->officer, 'SELECT cases.request_hold(?::uuid, ?, ?, ?, ?::date, NULL)', [$this->case, 'other', HRQ_REASON, 'en', hrqDay(10)->toDateString()]))->toBe('22023')
        ->and(hrqCode($this->officer, 'SELECT cases.request_hold(?::uuid, ?, ?, NULL, ?::date, NULL)', [$this->case, 'court_case', HRQ_REASON, hrqDay(10)->toDateString()]))->toBe('22023')
        ->and(hrqCode($this->officer, 'SELECT cases.request_hold(?::uuid, ?, ?, ?, NULL, NULL)', [$this->case, 'court_case', HRQ_REASON, 'en']))->toBe('22023');
});

it('lets only a case officer who sees a case in investigation ask, once at a time', function () {
    $outsider = hrqStaff('Outsider Hrq', 'case_officer', HRQ_OFFICE_B);
    $triaged = hrqCase('GMS-2019-001402', 'triage');

    expect(fn () => hrqAsk($this->supervisor, $this->case))->toThrow(TransitionRefused::class)
        ->and(fn () => hrqAsk($outsider, $this->case))->toThrow(CaseNotFound::class)
        ->and(fn () => hrqAsk($this->officer, $triaged))->toThrow(TransitionNotAllowed::class)
        ->and(hrqCode($this->supervisor, 'SELECT cases.request_hold(?::uuid, ?, ?, ?, ?::date, NULL)', [$this->case, 'court_case', HRQ_REASON, 'en', hrqDay(10)->toDateString()]))->toBe('42501');

    hrqAsk($this->officer, $this->case);
    $colleague = hrqStaff('Colleague Hrq', 'case_officer', HRQ_OFFICE_A);
    expect(fn () => hrqAsk($colleague, $this->case))->toThrow(TransitionNotAllowed::class)
        ->and(DB::scalar('SELECT count(*) FROM cases.hold_requests WHERE case_id = ?', [$this->case]))->toBe(1);
});

it('places the hold when a supervisor approves, with the officer\'s details', function () {
    $request = hrqAsk($this->officer, $this->case);
    expect($this->asRole('gms_staff', null, fn () => (new DecideHoldRequest)->approve($this->supervisor, $request)))->toBeString();
    $hold = (new DecideHoldRequest)->approve($this->supervisor, $request, sourceIp: '192.0.2.32');

    $placed = DB::selectOne(
        'SELECT h.reason_code, h.review_on::text AS review_on, h.placed_by, m.body, m.language, m.author_role
         FROM cases.holds h JOIN messaging.messages m ON m.id = h.message_id WHERE h.id = ?',
        [$hold],
    );
    expect(hrqState($this->case))->toBe('on_hold')
        ->and((array) $placed)->toBe([
            'reason_code' => 'court_case', 'review_on' => hrqDay(14)->toDateString(), 'placed_by' => $this->supervisor->id,
            'body' => HRQ_REASON, 'language' => 'am', 'author_role' => 'supervisor',
        ])
        ->and(hrqRow($request))->toBe([
            'public_reason' => HRQ_REASON, 'decision' => 'approved', 'decided_by' => $this->supervisor->id,
            'decline_reason' => null, 'hold_id' => $hold, 'decided' => true,
        ]);

    $event = DB::selectOne(
        "SELECT actor_ref, actor_role, subject, data::text AS data, host(source_ip) AS ip FROM audit.events WHERE case_id = ? AND action = 'hold.request_approved'",
        [$this->case],
    );
    expect($event)
        ->actor_ref->toBe($this->supervisor->id)->actor_role->toBe('supervisor')->subject->toBe("cases.hold_requests:{$request}")->ip->toBe('192.0.2.32')
        ->and(json_decode($event->data, true))->toEqualCanonicalizing(['hold' => $hold, 'review_on' => hrqDay(14)->toDateString()]);
});

it('takes a new review date on approval, checked as a hold\'s', function () {
    $request = hrqAsk($this->officer, $this->case);
    $decide = new DecideHoldRequest;

    expect(fn () => $decide->approve($this->supervisor, $request, hrqDay(31)))->toThrow(InvalidArgumentException::class)
        ->and(hrqRow($request)['decision'])->toBeNull()
        ->and(hrqState($this->case))->toBe('investigation');

    $hold = $decide->approve($this->supervisor, $request, hrqDay(20));
    expect(DB::scalar('SELECT review_on::text FROM cases.holds WHERE id = ?', [$hold]))->toBe(hrqDay(20)->toDateString())
        ->and(json_decode((string) DB::scalar("SELECT data::text FROM audit.events WHERE case_id = ? AND action = 'hold.request_approved'", [$this->case]), true)['review_on'])
        ->toBe(hrqDay(20)->toDateString());
});

it('records a declined request with its reason, and the case goes on', function () {
    $request = hrqAsk($this->officer, $this->case);
    $decide = new DecideHoldRequest;

    expect(fn () => $decide->decline($this->supervisor, $request, 'Too short'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $decide->decline($this->supervisor, $request, str_repeat('a', 2001)))->toThrow(InvalidArgumentException::class)
        ->and(hrqCode($this->supervisor, 'SELECT cases.decide_hold_request(?::uuid, false, NULL, NULL, NULL)', [$request]))->toBe('22023')
        ->and(hrqCode($this->supervisor, 'SELECT cases.decide_hold_request(?::uuid, NULL, NULL, NULL, NULL)', [$request]))->toBe('22023');

    $this->asRole('gms_staff', null, fn () => $decide->decline($this->supervisor, $request, HRQ_DECLINE));
    expect(hrqRow($request)['decision'])->toBeNull();
    $decide->decline($this->supervisor, $request, "  \n".HRQ_DECLINE.' ', '192.0.2.33');

    expect(hrqRow($request))->toBe([
        'public_reason' => HRQ_REASON, 'decision' => 'declined', 'decided_by' => $this->supervisor->id,
        'decline_reason' => HRQ_DECLINE, 'hold_id' => null, 'decided' => true,
    ])
        ->and(hrqState($this->case))->toBe('investigation')
        ->and(DB::scalar('SELECT count(*) FROM messaging.messages WHERE case_id = ?', [$this->case]))->toBe(0)
        ->and(DB::selectOne("SELECT actor_ref, subject, data::text AS data, host(source_ip) AS ip FROM audit.events WHERE case_id = ? AND action = 'hold.request_declined'", [$this->case]))
        ->actor_ref->toBe($this->supervisor->id)->subject->toBe("cases.hold_requests:{$request}")->data->toBe('{}')->ip->toBe('192.0.2.33');

    // A new request may follow a declined one.
    expect(hrqAsk($this->officer, $this->case, 10))->toBeString();
});

it('takes a decline reason of 10 to 2000 characters', function () {
    $decide = new DecideHoldRequest;

    $request = hrqAsk($this->officer, $this->case);
    $decide->decline($this->supervisor, $request, str_repeat('a', 10));
    expect(hrqRow($request)['decline_reason'])->toBe(str_repeat('a', 10));

    $request = hrqAsk($this->officer, $this->case);
    $decide->decline($this->supervisor, $request, str_repeat('b', 2000));
    expect(hrqRow($request)['decline_reason'])->toBe(str_repeat('b', 2000));

    $request = hrqAsk($this->officer, $this->case);
    expect(fn () => $decide->decline($this->supervisor, $request, str_repeat('c', 9)))->toThrow(InvalidArgumentException::class);
});

it('is decided once, by a supervisor who sees the case and did not ask', function () {
    $request = hrqAsk($this->officer, $this->case);
    $decide = new DecideHoldRequest;
    $outsider = hrqStaff('Outsider Supervisor Hrq', 'supervisor', HRQ_OFFICE_B);
    $head = hrqStaff('Head Hrq', 'office_head', HRQ_OFFICE_A);

    expect(fn () => $decide->approve($this->officer, $request))->toThrow(TransitionRefused::class)
        ->and(fn () => $decide->approve($head, $request))->toThrow(TransitionRefused::class)
        ->and(fn () => $decide->decline($head, $request, HRQ_DECLINE))->toThrow(TransitionRefused::class)
        ->and(fn () => $decide->approve($outsider, $request))->toThrow(CaseNotFound::class)
        ->and(fn () => $decide->approve($this->supervisor, '00000000-0000-7000-8000-000000000999'))->toThrow(CaseNotFound::class)
        ->and(hrqCode($head, 'SELECT cases.decide_hold_request(?::uuid, true, NULL, NULL, NULL)', [$request]))->toBe('42501')
        ->and(hrqRow($request)['decision'])->toBeNull();

    $decide->decline($this->supervisor, $request, HRQ_DECLINE);
    $other = hrqStaff('Second Supervisor Hrq', 'supervisor');
    expect(fn () => $decide->approve($other, $request))->toThrow(TransitionNotAllowed::class)
        ->and(fn () => $decide->decline($this->supervisor, $request, HRQ_DECLINE))->toThrow(TransitionNotAllowed::class)
        ->and(hrqRow($request)['decision'])->toBe('declined');
});

it('is never decided by the person who asked', function () {
    $both = hrqStaff('Officer Supervisor Hrq', 'case_officer', HRQ_OFFICE_A);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, 'supervisor', 'region', ?, ?)",
        [$both->id, $this->granter, $this->approver],
    );
    $request = hrqAsk($both, $this->case);

    expect(fn () => (new DecideHoldRequest)->approve($both, $request))->toThrow(TransitionRefused::class)
        ->and(hrqCode($both, 'SELECT cases.decide_hold_request(?::uuid, false, NULL, ?, NULL)', [$request, HRQ_DECLINE]))->toBe('42501')
        ->and(hrqRow($request)['decision'])->toBeNull()
        ->and((new DecideHoldRequest)->approve($this->supervisor, $request))->toBeString();
});

it('lets the queue handler decide on a senior-official case', function () {
    $handler = hrqStaff('Queue Handler Hrq', 'independent_queue_handler', independent: true);
    $officer = hrqStaff('Senior Officer Hrq', 'case_officer', independent: true);
    $senior = hrqCase('GMS-2019-001403', sensitivity: 'senior_official');

    $request = (new RequestHold)->handle($officer, $senior, HoldReason::StatutoryProcess, HRQ_REASON, 'en', hrqDay(7));
    $hold = (new DecideHoldRequest)->approve($handler, $request);

    expect(hrqState($senior))->toBe('on_hold')
        ->and(DB::scalar("SELECT actor_role FROM audit.events WHERE case_id = ? AND action = 'hold.request_approved'", [$senior]))->toBe('independent_queue_handler')
        ->and(DB::scalar('SELECT placed_by FROM cases.holds WHERE id = ?', [$hold]))->toBe($handler->id);
});

it('lapses when the case leaves investigation first', function () {
    $request = hrqAsk($this->officer, $this->case);
    (new PutOnHold)->handle($this->supervisor, $this->case, HoldReason::StatutoryProcess, HRQ_REASON, 'en', hrqDay(5));

    expect(hrqRow($request))->toBe([
        'public_reason' => HRQ_REASON, 'decision' => 'lapsed', 'decided_by' => null, 'decline_reason' => null, 'hold_id' => null, 'decided' => true,
    ])
        ->and(fn () => (new DecideHoldRequest)->approve($this->supervisor, $request))->toThrow(TransitionNotAllowed::class)
        ->and(DB::scalar('SELECT count(*) FROM cases.holds WHERE case_id = ?', [$this->case]))->toBe(1);

    // Back in investigation, a request is asked afresh.
    (new TransitionCase)->handle($this->supervisor, $this->case, CaseAction::ResumeCase, 'supervisor');
    expect(hrqAsk($this->officer, $this->case, 10))->toBeString();
});

it('leaves decided requests alone when the case moves on', function () {
    $declined = hrqAsk($this->officer, $this->case);
    (new DecideHoldRequest)->decline($this->supervisor, $declined, HRQ_DECLINE);
    $approved = hrqAsk($this->officer, $this->case);
    (new DecideHoldRequest)->approve($this->supervisor, $approved);

    expect(hrqRow($declined)['decision'])->toBe('declined')
        ->and(hrqRow($approved)['decision'])->toBe('approved');

    // and a case moving between other states lapses nothing
    $other = hrqCase('GMS-2019-001404', 'triage');
    DB::insert(
        "INSERT INTO cases.hold_requests (case_id, reason_code, public_reason, language, review_on, requested_by) VALUES (?, 'court_case', ?, 'en', ?, ?)",
        [$other, HRQ_REASON, hrqDay(5)->toDateString(), $this->officer->id],
    );
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'assigned' WHERE id = ?", [$other]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    expect(DB::scalar('SELECT decision FROM cases.hold_requests WHERE case_id = ?', [$other]))->toBeNull();
});

it('wipes the texts at the tombstone', function () {
    $request = hrqAsk($this->officer, $this->case);
    (new DecideHoldRequest)->decline($this->supervisor, $request, HRQ_DECLINE);
    $untouched = hrqCase('GMS-2019-001405');
    $kept = hrqAsk($this->officer, $untouched);

    DB::update('UPDATE cases.cases SET tombstoned_at = now() WHERE id = ?', [$this->case]);

    expect(hrqRow($request))->public_reason->toBeNull()->decline_reason->toBeNull()->decision->toBe('declined')
        ->and(hrqRow($kept)['public_reason'])->toBe(HRQ_REASON);
});

it('guards the table: never deleted, details fixed, decided once', function () {
    $request = hrqAsk($this->officer, $this->case);
    $refused = function (string $sql, array $bindings = []): bool {
        try {
            DB::transaction(fn () => DB::update($sql, $bindings));
        } catch (QueryException $e) {
            return $e->getCode() === '55000';
        }

        return false;
    };

    expect($refused('DELETE FROM cases.hold_requests WHERE id = ?', [$request]))->toBeTrue()
        ->and($refused("UPDATE cases.hold_requests SET reason_code = 'statutory_process' WHERE id = ?", [$request]))->toBeTrue()
        ->and($refused("UPDATE cases.hold_requests SET language = 'en' WHERE id = ?", [$request]))->toBeTrue()
        ->and($refused('UPDATE cases.hold_requests SET review_on = review_on + 1 WHERE id = ?', [$request]))->toBeTrue()
        ->and($refused('UPDATE cases.hold_requests SET requested_by = ? WHERE id = ?', [$this->supervisor->id, $request]))->toBeTrue()
        ->and($refused('UPDATE cases.hold_requests SET requested_at = requested_at - interval \'1 hour\' WHERE id = ?', [$request]))->toBeTrue()
        ->and($refused("UPDATE cases.hold_requests SET public_reason = 'Synthetic: another reason.' WHERE id = ?", [$request]))->toBeTrue();

    (new DecideHoldRequest)->decline($this->supervisor, $request, HRQ_DECLINE);

    expect($refused("UPDATE cases.hold_requests SET decision = 'approved' WHERE id = ?", [$request]))->toBeTrue()
        ->and($refused('UPDATE cases.hold_requests SET decided_by = ? WHERE id = ?', [$this->officer->id, $request]))->toBeTrue()
        ->and($refused('UPDATE cases.hold_requests SET decided_at = decided_at + interval \'1 hour\' WHERE id = ?', [$request]))->toBeTrue()
        ->and($refused("UPDATE cases.hold_requests SET decline_reason = 'Synthetic: another decline reason.' WHERE id = ?", [$request]))->toBeTrue()
        ->and($refused('UPDATE cases.hold_requests SET decline_reason = NULL, public_reason = NULL WHERE id = ?', [$request]))->toBeFalse();

    $approved = hrqAsk($this->officer, $this->case);
    $hold = (new DecideHoldRequest)->approve($this->supervisor, $approved);
    $other = hrqCase('GMS-2019-001406');
    $otherHold = (new PutOnHold)->handle($this->supervisor, $other, HoldReason::CourtCase, HRQ_REASON, 'en', hrqDay(5));
    expect($refused('UPDATE cases.hold_requests SET hold_id = ? WHERE id = ?', [$otherHold, $approved]))->toBeTrue()
        ->and(hrqRow($approved)['hold_id'])->toBe($hold);
});

it('holds its rules in the table too', function () {
    $insert = function (array $columns): ?string {
        $columns += [
            'case_id' => test()->case, 'reason_code' => 'court_case', 'public_reason' => HRQ_REASON, 'language' => 'en',
            'review_on' => hrqDay(5)->toDateString(), 'requested_by' => test()->officer->id, 'requested_at' => now()->subMinute(),
        ];
        try {
            DB::transaction(fn () => DB::insert(
                'INSERT INTO cases.hold_requests ('.implode(', ', array_keys($columns)).') VALUES ('.implode(', ', array_fill(0, count($columns), '?')).')',
                array_values($columns),
            ));
        } catch (QueryException $e) {
            return $e->getCode();
        }

        return null;
    };
    $sup = test()->supervisor->id;

    expect($insert(['reason_code' => 'other']))->toBe('23514')
        ->and($insert(['language' => 'xx']))->toBe('23514')
        ->and($insert(['public_reason' => '']))->toBe('23514')
        ->and($insert(['review_on' => hrqDay(31)->toDateString()]))->toBe('23514')
        ->and($insert(['decision' => 'approved', 'decided_by' => $sup]))->toBe('23514')
        ->and($insert(['decision' => 'other', 'decided_by' => $sup, 'decided_at' => now()]))->toBe('23514')
        ->and($insert(['decision' => 'lapsed', 'decided_by' => $sup, 'decided_at' => now()]))->toBe('23514')
        ->and($insert(['decision' => 'declined', 'decided_at' => now()]))->toBe('23514')
        ->and($insert(['decision' => 'declined', 'decided_by' => $sup, 'decided_at' => now()->subYear()]))->toBe('23514')
        ->and($insert(['decision' => 'approved', 'decided_by' => $sup, 'decided_at' => now(), 'decline_reason' => HRQ_DECLINE]))->toBe('23514')
        ->and($insert(['decision' => 'declined', 'decided_by' => $sup, 'decided_at' => now(), 'decline_reason' => 'Too short']))->toBe('23514')
        ->and($insert(['decision' => 'declined', 'decided_by' => $sup, 'decided_at' => now(), 'decline_reason' => HRQ_DECLINE]))->toBeNull()
        ->and($insert(['decision' => 'lapsed', 'decided_at' => now()]))->toBeNull()
        ->and($insert([]))->toBeNull()
        ->and($insert([]))->toBe('23505');

    $hold = (new PutOnHold)->handle(test()->supervisor, hrqCase('GMS-2019-001407'), HoldReason::CourtCase, HRQ_REASON, 'en', hrqDay(5));
    expect($insert(['decision' => 'declined', 'decided_by' => $sup, 'decided_at' => now(), 'decline_reason' => HRQ_DECLINE, 'hold_id' => $hold]))->toBe('23514');
});

it('lists a case\'s requests for those who see it', function () {
    $outsider = hrqStaff('Outsider Hrq', 'case_officer', HRQ_OFFICE_B);
    $first = hrqAsk($this->officer, $this->case);
    (new DecideHoldRequest)->decline($this->supervisor, $first, HRQ_DECLINE);
    $second = hrqAsk($this->officer, $this->case, 9, language: 'om');

    $rows = $this->asRole('gms_staff', null, fn () => (new ListHoldRequests)->handle($this->supervisor, $this->case));

    expect(array_column($rows, 'id'))->toBe([$first, $second])
        ->and($rows[0])->toMatchArray([
            'reason' => HoldReason::CourtCase, 'public_reason' => HRQ_REASON, 'language' => 'am', 'review_on' => hrqDay(14)->toDateString(),
            'requested_by' => $this->officer->id, 'requested_by_name' => 'Officer Hrq', 'decision' => 'declined',
            'decided_by' => $this->supervisor->id, 'decided_by_name' => 'Supervisor Hrq', 'decline_reason' => HRQ_DECLINE, 'hold_id' => null,
        ])
        ->and($rows[1])->toMatchArray(['language' => 'om', 'review_on' => hrqDay(9)->toDateString(), 'decision' => null, 'decided_by' => null, 'decided_by_name' => null])
        ->and(fn () => $this->asRole('gms_staff', null, fn () => (new ListHoldRequests)->handle($outsider, $this->case)))->toThrow(CaseNotFound::class)
        ->and($this->asRole('gms_staff', $outsider->id, fn () => DB::scalar('SELECT count(*) FROM cases.hold_requests')))->toBe(0);
});

it('shows a waiting request in the Approvals tab and as an approval waiting, never to the asker', function () {
    $head = hrqStaff('Head Hrq', 'office_head', HRQ_OFFICE_A);
    $both = hrqStaff('Officer Supervisor Hrq', 'case_officer', HRQ_OFFICE_A);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, 'supervisor', 'region', ?, ?)",
        [$both->id, $this->granter, $this->approver],
    );
    $mine = hrqCase('GMS-2019-001408');
    hrqAsk($this->officer, $this->case);
    hrqAsk($both, $mine);
    $decided = hrqCase('GMS-2019-001409');
    (new DecideHoldRequest)->decline($this->supervisor, hrqAsk($this->officer, $decided), HRQ_DECLINE);

    expect(hrqApprovals($this->supervisor))->toEqualCanonicalizing(['GMS-2019-001401', 'GMS-2019-001408'])
        ->and(hrqApprovals($both))->toBe(['GMS-2019-001401'])
        ->and(hrqApprovals($head))->toBe([])
        ->and(hrqWaiting($this->supervisor))->toEqualCanonicalizing([$this->case, $mine])
        ->and(hrqWaiting($both))->toBe([$this->case])
        ->and(hrqWaiting($head))->toBe([])
        ->and(hrqWaiting($this->officer))->toBe([]);

    // Once decided it is no longer waiting.
    (new DecideHoldRequest)->approve($this->supervisor, (string) DB::scalar('SELECT id FROM cases.hold_requests WHERE case_id = ?', [$mine]));
    expect(hrqApprovals($this->supervisor))->toBe(['GMS-2019-001401'])
        ->and(hrqWaiting($this->supervisor))->toBe([$this->case]);
});

it('shows the queue handler a waiting request only on a senior-official case', function () {
    $handler = hrqStaff('Queue Handler Hrq', 'independent_queue_handler', independent: true);
    $senior = hrqCase('GMS-2019-001410', sensitivity: 'senior_official');
    hrqAsk(hrqStaff('Senior Officer Hrq', 'case_officer', independent: true), $senior);
    hrqAsk($this->officer, $this->case);

    // The handler sees the ordinary case too, but cannot put it on hold.
    expect($this->asRole('gms_staff', $handler->id, fn () => DB::scalar('SELECT count(*) FROM cases.cases WHERE id = ?', [$this->case])))->toBe(1)
        ->and(hrqWaiting($handler))->toBe([$senior])
        ->and(hrqWaiting($this->supervisor))->toBe([$this->case]);
});
