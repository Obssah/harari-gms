<?php

use App\Actions\Sla\EscalateCases;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| The escalation ladder (issue #127; sla-escalation.md §5, rule 8).
| Synthetic staff and cases only. Every case is registered at local
| 2026-09-11 10:00: its resolution clock is due 2026-10-02 23:59:59, half
| its time is used on 2026-09-22 and 75 % on 2026-09-27.
*/

function escUtc(string $local): string
{
    return CarbonImmutable::parse($local, 'Africa/Addis_Ababa')->utc()->toIso8601ZuluString();
}

function escStaff(string $name, string $role, string $scopeKind, ?string $scopeId = null): string
{
    $id = test()->staff($name);
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $role, $scopeKind, $scopeId, test()->granter, test()->approver],
    );
    if ($scopeKind !== 'independent_queue') {
        DB::insert(
            'INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?) ON CONFLICT DO NOTHING',
            [$id, $scopeKind === 'office' ? $scopeId : null],
        );
    }

    return $id;
}

function escCase(?string $office, string $state = 'investigation', string $sensitivity = 'normal'): string
{
    $at = escUtc('2026-09-11 10:00');
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    $id = (string) DB::scalar(
        'INSERT INTO cases.cases (reference, lead_office_id, sensitivity, created_at, state_changed_at) VALUES (?, ?, ?, ?, ?) RETURNING id',
        ['GMS-2019-'.str_pad((string) random_int(1, 999999), 6, '0', STR_PAD_LEFT), $office, $sensitivity, $at, $at],
    );
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    if ($state !== 'registered') {
        escMove($id, $state, '2026-09-11 10:00');
    }

    return $id;
}

function escMove(string $caseId, string $state, string $local): void
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update(
        'UPDATE cases.cases SET state = ?, state_changed_at = ?, closure_reason = ?, closed_at = ? WHERE id = ?',
        [$state, escUtc($local), $state === 'closed' ? 'withdrawn' : null, $state === 'closed' ? escUtc($local) : null, $caseId],
    );
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
}

/** One escalation step at a local time; the case's level after it. */
function escAt(string $caseId, string $local): int
{
    return (int) DB::scalar('SELECT sla.escalate_at(?::uuid, ?::timestamptz)', [$caseId, escUtc($local)]);
}

/** @return array<int, mixed> the case's steps, oldest first */
function escEvents(string $caseId): array
{
    return DB::select(
        "SELECT e.level, e.from_level, e.trigger, e.reason,
                coalesce((SELECT string_agg(s.name, ',' ORDER BY s.name) FROM sla.escalation_alerts a
                          JOIN access.staff_users s ON s.id = a.staff_id WHERE a.event_id = e.id), '') AS alerted,
                (SELECT max(a.at_level) FROM sla.escalation_alerts a WHERE a.event_id = e.id) AS at_level
         FROM sla.escalation_events e WHERE e.case_id = ? ORDER BY e.occurred_at, e.from_level DESC, e.level",
        [$caseId],
    );
}

function escLevel(string $caseId): int
{
    return (int) DB::scalar('SELECT escalation_level FROM cases.cases WHERE id = ?', [$caseId]);
}

function escReply(string $caseId, string $sentBy, string $local): void
{
    DB::insert(
        "INSERT INTO sla.interim_replies (case_id, clock_id, reason_code, new_due_date, sent_by, sent_at)
         SELECT ?, id, 'complex_matter', '2026-10-12', ?, ? FROM sla.case_clocks WHERE case_id = ? AND kind = 'resolution' AND stopped_at IS NULL",
        [$caseId, $sentBy, escUtc($local), $caseId],
    );
}

function escTransfers(string $caseId, int $count): void
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update('UPDATE cases.cases SET transfer_count = ? WHERE id = ?', [$count, $caseId]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
}

function escSqlState(Closure $callback): string
{
    DB::beginTransaction();
    try {
        $callback();
        DB::commit();

        return 'none';
    } catch (QueryException $e) {
        DB::rollBack();

        return (string) $e->getCode();
    }
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Esc');
    $this->approver = $this->staff('Approver Esc');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('O-ESC', 'Synthetic office') RETURNING id");
    $this->officer = escStaff('A Officer Esc', 'case_officer', 'office', $this->office);
    $this->supervisor = escStaff('B Supervisor Esc', 'supervisor', 'office', $this->office);
    $this->head = escStaff('C Office Head Esc', 'office_head', 'office', $this->office);
    $this->l3 = escStaff('D Grievance Head Esc', 'grievance_office_head', 'region');
    $this->case = escCase($this->office);
});

it('does nothing before half the time is used', function () {
    expect(escAt($this->case, '2026-09-21 10:00'))->toBe(0)
        ->and(escEvents($this->case))->toBe([]);
});

it('reminds the case officer once at 50 %, without raising the level', function () {
    escAt($this->case, '2026-09-23 10:00');
    escAt($this->case, '2026-09-24 10:00');

    $events = escEvents($this->case);
    expect($events)->toHaveCount(1)
        ->and([$events[0]->level, $events[0]->trigger, $events[0]->reason, $events[0]->alerted])
        ->toBe([0, 'threshold', 'half_time', 'A Officer Esc'])
        ->and(escLevel($this->case))->toBe(0);
});

it('alerts the supervisor at the policy at-risk share (L1)', function () {
    // 75 % of 517 h 59 min 59 s is used at about 2026-09-27 14:30.
    expect(escAt($this->case, '2026-09-27 14:20'))->toBe(0)
        ->and(escAt($this->case, '2026-09-27 14:40'))->toBe(1);

    $last = escEvents($this->case)[1];
    expect([$last->from_level, $last->level, $last->trigger, $last->reason, $last->alerted])
        ->toBe([0, 1, 'threshold', 'at_risk', 'B Supervisor Esc'])
        ->and(escLevel($this->case))->toBe(1);
});

it('goes straight to the Grievance Office head on a breach without an interim reply (L3)', function () {
    expect(escAt($this->case, '2026-10-03 01:00'))->toBe(3);

    $events = escEvents($this->case);
    expect($events)->toHaveCount(1)
        ->and([$events[0]->from_level, $events[0]->level, $events[0]->trigger, $events[0]->reason, $events[0]->alerted])
        ->toBe([0, 3, 'breach', 'breach_without_reply', 'D Grievance Head Esc'])
        ->and(escLevel($this->case))->toBe(3)
        ->and(DB::scalar("SELECT data->>'reason' FROM audit.events WHERE case_id = ? AND action = 'sla.escalated'", [$this->case]))
        ->toBe('breach_without_reply');
});

it('alerts the office head on a breach with an interim reply (L2), and L3 after 7 days late', function () {
    escReply($this->case, $this->officer, '2026-10-01 10:00');

    expect(escAt($this->case, '2026-10-03 01:00'))->toBe(2)
        ->and(escAt($this->case, '2026-10-09 23:00'))->toBe(2)
        ->and(escAt($this->case, '2026-10-10 01:00'))->toBe(3);

    $events = escEvents($this->case);
    expect(array_map(fn ($e) => [$e->level, $e->reason, $e->alerted], $events))->toBe([
        [2, 'breach_with_reply', 'C Office Head Esc'],
        [3, 'breach_over_7_days', 'D Grievance Head Esc'],
    ]);
});

it('counts only an interim reply sent before the moment', function () {
    escReply($this->case, $this->officer, '2026-10-05 10:00');

    expect(escAt($this->case, '2026-10-03 01:00'))->toBe(3);
});

it('sends any breach on an urgent case to L3', function () {
    DB::update('UPDATE cases.cases SET is_urgent = true WHERE id = ?', [$this->case]);
    escReply($this->case, $this->officer, '2026-10-01 10:00');

    expect(escAt($this->case, '2026-10-03 01:00'))->toBe(3)
        ->and(escEvents($this->case)[0]->reason)->toBe('urgent_breach');
});

it('raises a first-response breach to L1, and to L3 on an urgent case', function () {
    $case = escCase($this->office, 'assigned');
    expect(escAt($case, '2026-09-16 22:00'))->toBe(0)
        ->and(escAt($case, '2026-09-18 10:00'))->toBe(1)
        ->and(escEvents($case)[0]->reason)->toBe('first_response_breach')
        ->and((string) DB::scalar('SELECT k.kind FROM sla.escalation_events e JOIN sla.case_clocks k ON k.id = e.clock_id WHERE e.case_id = ?', [$case]))
        ->toBe('first_response');

    $urgent = escCase($this->office, 'assigned');
    DB::update('UPDATE cases.cases SET is_urgent = true WHERE id = ?', [$urgent]);
    expect(escAt($urgent, '2026-09-18 10:00'))->toBe(3)
        ->and((string) DB::scalar('SELECT k.kind FROM sla.escalation_events e JOIN sla.case_clocks k ON k.id = e.clock_id WHERE e.case_id = ?', [$urgent]))
        ->toBe('first_response');
});

it('raises a case that reached the transfer cap to L3', function () {
    escTransfers($this->case, 1);
    expect(escAt($this->case, '2026-09-15 10:00'))->toBe(0);

    escTransfers($this->case, 2);
    expect(escAt($this->case, '2026-09-15 10:00'))->toBe(3)
        ->and(escEvents($this->case)[0]->trigger)->toBe('transfer_cap');
});

it('only goes up while the case is in breach', function () {
    escAt($this->case, '2026-10-03 01:00');
    escReply($this->case, $this->officer, '2026-10-03 02:00');

    expect(escAt($this->case, '2026-10-03 03:00'))->toBe(3)
        ->and(escEvents($this->case))->toHaveCount(1);
});

it('returns to L0 when the case leaves the breach, alerting nobody', function () {
    escAt($this->case, '2026-10-03 01:00');
    DB::update(
        "UPDATE sla.case_clocks SET extension_days = 10, due_at = due_at + interval '10 days' WHERE case_id = ? AND kind = 'resolution'",
        [$this->case],
    );

    expect(escAt($this->case, '2026-10-03 02:00'))->toBe(0);

    $events = escEvents($this->case);
    expect(array_map(fn ($e) => [$e->from_level, $e->level, $e->trigger, $e->alerted], $events))->toBe([
        [0, 3, 'breach', 'D Grievance Head Esc'],
        [3, 0, 'reset', ''],
        [0, 0, 'threshold', 'A Officer Esc'],
    ])->and(DB::scalar("SELECT count(*) FROM audit.events WHERE case_id = ? AND action = 'sla.escalation_reset'", [$this->case]))->toBe(1);
});

it('returns to L0 when the case is closed', function () {
    escAt($this->case, '2026-10-03 01:00');
    escMove($this->case, 'closed', '2026-10-04 10:00');

    expect(escAt($this->case, '2026-10-05 10:00'))->toBe(0)
        ->and(escEvents($this->case)[1]->reason)->toBe('left_breach')
        ->and(escAt($this->case, '2026-10-06 10:00'))->toBe(0)
        ->and(escEvents($this->case))->toHaveCount(2);
});

it('does not count an open pause as used time or as a breach', function () {
    escMove($this->case, 'awaiting_citizen', '2026-09-15 10:00');

    expect(escAt($this->case, '2026-10-05 10:00'))->toBe(0)
        ->and(escEvents($this->case))->toBe([]);
});

it('skips an excluded person and alerts the next level instead (rule 8)', function () {
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'line_manager')", [$this->case, $this->supervisor]);

    expect(escAt($this->case, '2026-09-28 10:00'))->toBe(1);

    $event = escEvents($this->case)[0];
    expect([$event->level, $event->alerted, $event->at_level])->toBe([1, 'C Office Head Esc', 2])
        ->and(DB::scalar('SELECT count(*) FROM sla.escalation_alerts WHERE staff_id = ?', [$this->supervisor]))->toBe(0)
        ->and(DB::select('SELECT staff_id, at_level FROM sla.escalation_skips'))->toEqual([(object) ['staff_id' => $this->supervisor, 'at_level' => 1]])
        ->and(DB::scalar("SELECT data->>'skipped' FROM audit.events WHERE case_id = ? AND action = 'sla.escalated' AND data->>'level' = '1'", [$this->case]))->toBe('1');
});

it('keeps the alert at its level while someone there is not excluded', function () {
    $other = escStaff('E Supervisor Esc', 'supervisor', 'office', $this->office);
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'declaration')", [$this->case, $this->supervisor]);

    escAt($this->case, '2026-09-28 10:00');

    $event = escEvents($this->case)[0];
    expect([$event->alerted, $event->at_level])->toBe(['E Supervisor Esc', 1])
        ->and(DB::scalar('SELECT count(*) FROM sla.escalation_skips'))->toBe(1);
});

it('alerts nobody, and still records the step, when everyone up to L3 is excluded', function () {
    foreach ([$this->l3] as $staff) {
        DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $staff]);
    }

    expect(escAt($this->case, '2026-10-03 01:00'))->toBe(3)
        ->and(escEvents($this->case)[0]->alerted)->toBe('');
});

it('keeps senior-official cases in the independent queue', function () {
    $handler = escStaff('F Queue Handler Esc', 'independent_queue_handler', 'independent_queue');
    $queueSupervisor = escStaff('G Queue Supervisor Esc', 'supervisor', 'independent_queue');
    $case = escCase($this->office, 'investigation', 'senior_official');

    escAt($case, '2026-09-23 10:00');
    escAt($case, '2026-09-28 10:00');
    escReply($case, $handler, '2026-10-01 10:00');
    escAt($case, '2026-10-03 01:00');
    escAt($case, '2026-10-11 01:00');

    expect(array_map(fn ($e) => [$e->level, $e->alerted], escEvents($case)))->toBe([
        [0, 'F Queue Handler Esc'],
        [1, 'G Queue Supervisor Esc'],
        [2, 'G Queue Supervisor Esc'],
        [3, 'D Grievance Head Esc'],
    ]);
});

it('sends triage cases to the triage officer, the regional supervisor, then the Grievance Office head', function () {
    escStaff('H Triage Officer Esc', 'triage_officer', 'region');
    escStaff('I Triage Supervisor Esc', 'supervisor', 'region');
    $case = escCase(null, 'triage');

    escAt($case, '2026-09-23 10:00');
    escAt($case, '2026-09-28 10:00');
    escReply($case, $this->officer, '2026-10-01 10:00');
    escAt($case, '2026-10-03 01:00');

    expect(array_map(fn ($e) => [$e->level, $e->alerted], escEvents($case)))->toBe([
        [0, 'H Triage Officer Esc'],
        [1, 'I Triage Supervisor Esc'],
        [2, 'D Grievance Head Esc'],
    ]);
});

it('never alerts someone whose role has ended or who is not active', function () {
    DB::update("UPDATE access.role_assignments SET valid_to = now() - interval '1 day', valid_from = now() - interval '2 days' WHERE staff_user_id = ?", [$this->supervisor]);
    DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = now() WHERE id = ?", [$this->head]);

    escAt($this->case, '2026-09-28 10:00');

    expect([escEvents($this->case)[0]->alerted, escEvents($this->case)[0]->at_level])->toBe(['D Grievance Head Esc', 3]);
});

it('keeps escalation rows unchanged and refuses steps that break the ladder', function () {
    escAt($this->case, '2026-10-03 01:00');

    expect(escSqlState(fn () => DB::update('UPDATE sla.escalation_events SET level = 2')))->toBe('55000')
        ->and(escSqlState(fn () => DB::delete('DELETE FROM sla.escalation_alerts')))->toBe('55000')
        ->and(escSqlState(fn () => DB::insert(
            "INSERT INTO sla.escalation_events (case_id, from_level, level, trigger, reason) VALUES (?, 3, 2, 'breach', 'breach_with_reply')",
            [$this->case],
        )))->toBe('23514')
        ->and(escSqlState(fn () => DB::insert(
            "INSERT INTO sla.escalation_events (case_id, from_level, level, trigger, reason) VALUES (?, 0, 2, 'breach', 'at_risk')",
            [$this->case],
        )))->toBe('23514')
        ->and(escSqlState(fn () => DB::insert(
            "INSERT INTO sla.escalation_events (case_id, from_level, level, trigger, reason) VALUES (?, 0, 0, 'breach', 'half_time')",
            [$this->case],
        )))->toBe('23514')
        ->and(escSqlState(fn () => DB::insert(
            "INSERT INTO sla.escalation_events (case_id, from_level, level, trigger, reason) VALUES (?, 0, 0, 'reset', 'left_breach')",
            [$this->case],
        )))->toBe('23514');
});

it('lets case staff read the steps and alerts, and only an auditor under audit_review read the skips', function () {
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'line_manager')", [$this->case, $this->supervisor]);
    escAt($this->case, '2026-09-28 10:00');
    $auditor = escStaff('J Auditor Esc', 'auditor', 'region');
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, 'auditor', 'region', ?, ?)",
        [$this->supervisor, $this->granter, $this->approver],
    );
    $outsider = $this->staff('K Outsider Esc');

    $read = fn (string $staff, string $purpose = 'case_work') => $this->asRole('gms_staff', $staff, function () use ($purpose) {
        DB::select("SELECT set_config('app.purpose', ?, true)", [$purpose]);

        return [
            (int) DB::scalar('SELECT count(*) FROM sla.escalation_events'),
            (int) DB::scalar('SELECT count(*) FROM sla.escalation_alerts'),
            (int) DB::scalar('SELECT count(*) FROM sla.escalation_skips'),
        ];
    });

    expect($read($this->officer))->toBe([1, 1, 0])
        ->and($read($this->officer, 'audit_review'))->toBe([1, 1, 0])
        ->and($read($outsider))->toBe([0, 0, 0])
        ->and($read($auditor))->toBe([1, 1, 0])
        ->and($read($auditor, 'audit_review'))->toBe([1, 1, 1])
        ->and($read($this->supervisor, 'audit_review'))->toBe([0, 0, 0]);
});

it('never alerts the staff of another office', function () {
    $elsewhere = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('O-ESC-2', 'Synthetic office 2') RETURNING id");
    escStaff('L Other Officer Esc', 'case_officer', 'office', $elsewhere);
    escStaff('M Other Supervisor Esc', 'supervisor', 'office', $elsewhere);
    escStaff('N Other Head Esc', 'office_head', 'office', $elsewhere);
    escReply($this->case, $this->officer, '2026-10-01 10:00');

    escAt($this->case, '2026-09-23 10:00');
    escAt($this->case, '2026-09-28 10:00');
    escAt($this->case, '2026-10-03 01:00');

    expect(array_map(fn ($e) => $e->alerted, escEvents($this->case)))
        ->toBe(['A Officer Esc', 'B Supervisor Esc', 'C Office Head Esc']);
});

it('counts an extension and an open pause together', function () {
    DB::update(
        "UPDATE sla.case_clocks SET extension_days = 10, due_at = due_at + interval '10 days' WHERE case_id = ? AND kind = 'resolution'",
        [$this->case],
    );
    escMove($this->case, 'awaiting_citizen', '2026-10-10 10:00');

    // Due 2026-10-12 with the extension; the open pause moves it 3 days on.
    expect(escAt($this->case, '2026-10-13 01:00'))->toBe(1)
        ->and(escEvents($this->case)[0]->reason)->toBe('at_risk');
});

it('lets only the worker run the escalation', function () {
    $worker = fn () => $this->asRole('gms_worker', null, fn () => app(EscalateCases::class)->handle());

    expect($worker())->toMatchArray(['steps' => 1])
        ->and($this->isDenied(fn () => $this->asRole('gms_staff', $this->l3, fn () => DB::select('SELECT sla.escalate(?::uuid)', [$this->case]))))->toBeTrue()
        ->and($this->isDenied(fn () => $this->asRole('gms_staff', $this->l3, fn () => DB::select('SELECT sla.cases_to_escalate()'))))->toBeTrue()
        ->and($this->isDenied(fn () => $this->asRole('gms_worker', null, fn () => DB::select('SELECT sla.escalate_at(?::uuid, now())', [$this->case]))))->toBeTrue()
        ->and(DB::select(
            "SELECT p.oid::regprocedure::text AS fn, r AS role FROM pg_proc p CROSS JOIN unnest(ARRAY['gms_staff', 'gms_worker', 'gms_citizen']) r
             WHERE p.pronamespace = 'sla'::regnamespace
               AND p.proname IN ('escalate_at', 'route_alert', 'escalation_candidates', 'wanted_escalation')
               AND has_function_privilege(r, p.oid, 'EXECUTE')",
        ))->toBe([]);
});

it('escalates every case with a running clock or a raised level from the command', function () {
    $closed = escCase($this->office);
    escAt($closed, '2026-10-03 01:00');
    escMove($closed, 'closed', '2026-10-04 10:00');
    $done = escCase($this->office);
    escMove($done, 'closed', '2026-09-12 10:00');

    $this->artisan('gms:sla-escalate')
        ->expectsOutputToContain('Checked 2 case(s); 2 escalation step(s).')
        ->assertSuccessful();

    expect(escLevel($this->case))->toBe(3)
        ->and(escLevel($closed))->toBe(0)
        ->and(escEvents($done))->toBe([]);
});

/** An open information request on the case, with its reminders (issue #152). */
function escRequest(string $caseId, string $opened, int $reminders, ?string $lastReminder): string
{
    $message = (string) DB::scalar(
        "SELECT messaging.append(c, 'staff', ?::uuid, 'case_officer', 'Synthetic: please send the permit number.', 'en', NULL) FROM cases.cases c WHERE c.id = ?",
        [test()->officer, $caseId],
    );

    return (string) DB::scalar(
        'INSERT INTO messaging.information_requests (case_id, message_id, requested_by, opened_at, reminders_sent, last_reminder_at) VALUES (?, ?, ?, ?, ?, ?) RETURNING id',
        [$caseId, $message, test()->officer, escUtc($opened), $reminders, $lastReminder === null ? null : escUtc($lastReminder)],
    );
}

describe('an information request left unanswered (issue #152)', function () {
    beforeEach(function () {
        escMove($this->case, 'awaiting_citizen', '2026-09-15 10:00');
    });

    it('alerts the supervisor a day after the second reminder (L1)', function () {
        escRequest($this->case, '2026-09-15 10:00', 2, '2026-09-25 10:00');

        expect(escAt($this->case, '2026-09-26 09:00'))->toBe(0)
            ->and(escAt($this->case, '2026-09-26 10:30'))->toBe(1)
            ->and(escAt($this->case, '2026-09-27 10:30'))->toBe(1);

        $events = escEvents($this->case);
        expect($events)->toHaveCount(1)
            ->and([$events[0]->from_level, $events[0]->level, $events[0]->trigger, $events[0]->reason, $events[0]->alerted])
            ->toBe([0, 1, 'information_request', 'information_unanswered', 'B Supervisor Esc'])
            ->and(escLevel($this->case))->toBe(1);
    });

    it('waits for the second reminder', function () {
        escRequest($this->case, '2026-09-15 10:00', 1, '2026-09-20 10:00');

        expect(escAt($this->case, '2026-09-30 10:00'))->toBe(0)
            ->and(escEvents($this->case))->toBe([]);
    });

    it('returns to L0 once the request has ended', function () {
        $request = escRequest($this->case, '2026-09-15 10:00', 2, '2026-09-25 10:00');
        escAt($this->case, '2026-09-26 10:30');
        DB::update("UPDATE messaging.information_requests SET ended_at = ?, outcome = 'cancelled' WHERE id = ?", [escUtc('2026-09-27 10:00'), $request]);

        expect(escAt($this->case, '2026-09-27 11:00'))->toBe(0);

        $last = escEvents($this->case)[1];
        expect([$last->from_level, $last->level, $last->trigger, $last->reason])->toBe([1, 0, 'reset', 'left_breach']);
    });

    it('keeps a higher level', function () {
        escRequest($this->case, '2026-09-15 10:00', 2, '2026-09-25 10:00');
        escTransfers($this->case, 2);

        expect(escAt($this->case, '2026-09-26 10:30'))->toBe(3)
            ->and(escEvents($this->case)[0]->reason)->toBe('transfer_cap');
    });

    it('accepts the new reason only with its trigger and level', function () {
        $insert = fn (string $trigger, int $level) => escSqlState(fn () => DB::insert(
            'INSERT INTO sla.escalation_events (case_id, from_level, level, trigger, reason) VALUES (?, 0, ?, ?, ?)',
            [$this->case, $level, $trigger, 'information_unanswered'],
        ));

        expect($insert('information_request', 1))->toBe('none')
            ->and($insert('information_request', 2))->toBe('23514')
            ->and($insert('threshold', 1))->toBe('23514');
    });
});

describe('an on-hold review date passed (issue #154)', function () {
    beforeEach(function () {
        escMove($this->case, 'on_hold', '2026-09-15 10:00');
        $this->hold = (string) DB::scalar(
            "INSERT INTO cases.holds (case_id, reason_code, message_id, review_on, placed_by, placed_at)
             VALUES (?, 'court_case', (SELECT messaging.append(c, 'staff', ?::uuid, 'supervisor', 'Synthetic: a court is hearing it.', 'en', NULL) FROM cases.cases c WHERE c.id = ?), '2026-09-25', ?, ?)
             RETURNING id",
            [$this->case, $this->supervisor, $this->case, $this->supervisor, escUtc('2026-09-15 10:00')],
        );
        // The last day of the 3 working days after the review date.
        $this->edge = (string) DB::scalar("SELECT sla.add_working_days('2026-09-25', 3)::text");
    });

    it('alerts the supervisor once the review date is passed by 3 working days (L1)', function () {
        $next = CarbonImmutable::parse($this->edge)->addDay()->toDateString();

        expect(escAt($this->case, $this->edge.' 23:00'))->toBe(0)
            ->and(escAt($this->case, $next.' 00:30'))->toBe(1);

        $events = escEvents($this->case);
        expect($events)->toHaveCount(1)
            ->and([$events[0]->from_level, $events[0]->level, $events[0]->trigger, $events[0]->reason, $events[0]->alerted])
            ->toBe([0, 1, 'on_hold_review', 'hold_review_overdue', 'B Supervisor Esc']);
    });

    it('accepts the new reason only with its trigger and level', function () {
        $insert = fn (string $trigger, int $level) => escSqlState(fn () => DB::insert(
            'INSERT INTO sla.escalation_events (case_id, from_level, level, trigger, reason) VALUES (?, 0, ?, ?, ?)',
            [$this->case, $level, $trigger, 'hold_review_overdue'],
        ));

        expect($insert('on_hold_review', 1))->toBe('none')
            ->and($insert('on_hold_review', 2))->toBe('23514')
            ->and($insert('threshold', 1))->toBe('23514');
    });

    it('returns to L0 once the case resumes', function () {
        $next = CarbonImmutable::parse($this->edge)->addDay()->toDateString();
        escAt($this->case, $next.' 00:30');
        escMove($this->case, 'investigation', $next.' 09:00');

        expect(DB::scalar('SELECT outcome FROM cases.holds WHERE id = ?', [$this->hold]))->toBe('resumed')
            ->and(escAt($this->case, $next.' 10:00'))->toBe(0)
            ->and(escEvents($this->case)[1]->reason)->toBe('left_breach');
    });
});

/** An escalation step written directly, as test set-up (issue #156). */
function escStep(string $caseId, int $from, int $level, string $trigger, string $reason, string $at): void
{
    DB::insert(
        'INSERT INTO sla.escalation_events (case_id, from_level, level, trigger, reason, occurred_at) VALUES (?, ?, ?, ?, ?, ?)',
        [$caseId, $from, $level, $trigger, $reason, $at],
    );
}

function escSetLevel(string $caseId, int $level): void
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update('UPDATE cases.cases SET escalation_level = ? WHERE id = ?', [$level, $caseId]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
}

describe('L1 with no action (issue #156)', function () {
    beforeEach(function () {
        // L1 (at risk) at about 2026-09-27 14:30; the 3 working days end on $edge.
        escAt($this->case, '2026-09-27 14:40');
        $this->edge = (string) DB::scalar("SELECT sla.add_working_days('2026-09-27', 3)::text");
        $this->next = CarbonImmutable::parse($this->edge)->addDay()->toDateString();
    });

    it('alerts the office head after 3 working days at L1 with no staff action (L2)', function () {
        expect(escAt($this->case, $this->edge.' 23:00'))->toBe(1)
            ->and(escAt($this->case, $this->next.' 00:30'))->toBe(2);

        $last = escEvents($this->case)[1];
        expect([$last->from_level, $last->level, $last->trigger, $last->reason, $last->alerted])
            ->toBe([1, 2, 'no_action', 'l1_no_action', 'C Office Head Esc'])
            ->and(escLevel($this->case))->toBe(2);
    });

    it('stays at L1 once staff have acted on the case', function () {
        DB::select(
            "SELECT audit.append('staff', ?::uuid, 'case_officer', 'case.note_added', ?::uuid, 'cases.cases:' || ?, '{}'::jsonb, NULL)",
            [$this->officer, $this->case, $this->case],
        );

        expect(escAt($this->case, $this->next.' 00:30'))->toBe(1)
            ->and(escEvents($this->case))->toHaveCount(1);
    });

    it('counts only staff actions', function () {
        DB::select(
            "SELECT audit.append('system', NULL, NULL, 'case.reminded', ?::uuid, 'cases.cases:' || ?, '{}'::jsonb, NULL)",
            [$this->case, $this->case],
        );

        expect(escAt($this->case, $this->next.' 00:30'))->toBe(2);
    });

    it('returns to L1 when staff act at L2, and counts the days anew', function () {
        escAt($this->case, $this->next.' 00:30');
        DB::select(
            "SELECT audit.append('staff', ?::uuid, 'case_officer', 'case.note_added', ?::uuid, 'cases.cases:' || ?, '{}'::jsonb, NULL)",
            [$this->officer, $this->case, $this->case],
        );

        expect(escAt($this->case, $this->next.' 01:00'))->toBe(1)
            ->and(array_map(fn (object $e): string => $e->reason, escEvents($this->case)))
            ->toBe(['at_risk', 'l1_no_action', 'left_breach', 'at_risk'])
            ->and(escAt($this->case, $this->next.' 02:00'))->toBe(1);
    });

    it('counts from the latest L1 step, even one made at the moment of a reset', function () {
        $case = escCase($this->office);
        escStep($case, 0, 1, 'threshold', 'at_risk', escUtc('2026-09-14 10:00'));
        escStep($case, 1, 0, 'reset', 'left_breach', escUtc('2026-09-15 10:00'));
        escStep($case, 0, 1, 'threshold', 'at_risk', escUtc('2026-09-15 10:00'));
        escSetLevel($case, 1);

        expect(escAt($case, '2026-09-21 10:00'))->toBe(2);
    });

    it('needs an L1 step, not any step', function () {
        $case = escCase($this->office);
        escStep($case, 0, 2, 'breach', 'breach_with_reply', escUtc('2026-09-12 10:00'));
        escSetLevel($case, 2);

        expect(escAt($case, '2026-09-18 10:00'))->toBe(0);
    });

    it('does not count staff actions from before the L1 step', function () {
        $case = escCase($this->office);
        escMove($case, 'awaiting_citizen', '2026-09-15 10:00');
        DB::select(
            "SELECT audit.append('staff', ?::uuid, 'case_officer', 'case.note_added', ?::uuid, 'cases.cases:' || ?, '{}'::jsonb, NULL)",
            [$this->officer, $case, $case],
        );
        escStep($case, 0, 1, 'information_request', 'information_unanswered', (string) DB::scalar("SELECT clock_timestamp() + interval '1 minute'"));
        escSetLevel($case, 1);

        expect((int) DB::scalar("SELECT sla.escalate_at(?::uuid, clock_timestamp() + interval '10 days')", [$case]))->toBe(2);
    });

    it('accepts the new reason only with its trigger and level', function () {
        $insert = fn (string $trigger, int $level) => escSqlState(fn () => DB::insert(
            'INSERT INTO sla.escalation_events (case_id, from_level, level, trigger, reason) VALUES (?, 0, ?, ?, ?)',
            [$this->case, $level, $trigger, 'l1_no_action'],
        ));

        expect($insert('no_action', 2))->toBe('none')
            ->and($insert('no_action', 1))->toBe('23514')
            ->and($insert('breach', 2))->toBe('23514');
    });
});

/*
| L0 goes to the officer who accepted the case (issue #168; Q50).
*/

/** The case's open assignment, accepted by $staffId. */
function escAccept(string $caseId, string $officeId, string $staffId): void
{
    DB::update('UPDATE cases.assignments SET ended_at = clock_timestamp() WHERE case_id = ? AND ended_at IS NULL', [$caseId]);
    DB::insert(
        'INSERT INTO cases.assignments (case_id, office_id, officer_id, accepted_at) VALUES (?, ?, ?, clock_timestamp())',
        [$caseId, $officeId, $staffId],
    );
}

it('reminds only the officer who accepted the case at L0, and every officer of the office before that', function () {
    $other = escStaff('A Second Officer Esc', 'case_officer', 'office', $this->office);
    $accepted = escCase($this->office);
    escAccept($accepted, $this->office, $other);
    $open = escCase($this->office); // nobody has accepted it

    escAt($accepted, '2026-09-23 10:00');
    escAt($open, '2026-09-23 10:00');

    expect([escEvents($accepted)[0]->alerted, escEvents($accepted)[0]->at_level])->toBe(['A Second Officer Esc', 0])
        ->and(escEvents($open)[0]->alerted)->toBe('A Officer Esc,A Second Officer Esc');
});

it('alerts the ladder above L0 as before when the case was accepted', function () {
    escAccept($this->case, $this->office, $this->officer);

    escAt($this->case, '2026-09-28 10:00');

    expect([escEvents($this->case)[0]->level, escEvents($this->case)[0]->alerted])->toBe([1, 'B Supervisor Esc']);
});

it('climbs to L1 when the officer who accepted is excluded or no longer active (rule 8)', function () {
    escStaff('A Second Officer Esc', 'case_officer', 'office', $this->office);
    $excluded = escCase($this->office);
    escAccept($excluded, $this->office, $this->officer);
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$excluded, $this->officer]);
    $gone = escStaff('A3 Officer Esc', 'case_officer', 'office', $this->office);
    $left = escCase($this->office);
    escAccept($left, $this->office, $gone);
    DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = now() WHERE id = ?", [$gone]);

    escAt($excluded, '2026-09-23 10:00');
    escAt($left, '2026-09-23 10:00');

    expect([escEvents($excluded)[0]->alerted, escEvents($excluded)[0]->at_level])->toBe(['B Supervisor Esc', 1])
        ->and([escEvents($left)[0]->alerted, escEvents($left)[0]->at_level])->toBe(['B Supervisor Esc', 1]);
});

it('reminds only the queue handler who accepted a senior-official case', function () {
    escStaff('F Queue Handler Esc', 'independent_queue_handler', 'independent_queue');
    $taken = escStaff('F2 Queue Handler Esc', 'independent_queue_handler', 'independent_queue');
    $case = escCase($this->office, 'investigation', 'senior_official');
    escAccept($case, $this->office, $taken);

    escAt($case, '2026-09-23 10:00');

    expect(escEvents($case)[0]->alerted)->toBe('F2 Queue Handler Esc');
});

it('looks only at the open assignment: an earlier officer is not reminded, and an unaccepted one reminds the office', function () {
    $other = escStaff('A Second Officer Esc', 'case_officer', 'office', $this->office);
    $moved = escCase($this->office);
    escAccept($moved, $this->office, $this->officer);
    escAccept($moved, $this->office, $other);
    $returned = escCase($this->office);
    escAccept($returned, $this->office, $this->officer);
    DB::update('UPDATE cases.assignments SET ended_at = clock_timestamp() WHERE case_id = ?', [$returned]);
    DB::insert('INSERT INTO cases.assignments (case_id, office_id) VALUES (?, ?)', [$returned, $this->office]);

    escAt($moved, '2026-09-23 10:00');
    escAt($returned, '2026-09-23 10:00');

    expect(escEvents($moved)[0]->alerted)->toBe('A Second Officer Esc')
        ->and([escEvents($returned)[0]->alerted, escEvents($returned)[0]->at_level])->toBe(['A Officer Esc,A Second Officer Esc', 0]);
});

/**
 * Publish a default standard policy version as $admin (D06, issue #280).
 *
 * @param  array<string, int>  $numbers
 * @return string the new version's id, or the SQLSTATE that refused it
 */
function escPublish(string $admin, array $numbers): string
{
    DB::statement('SET LOCAL ROLE gms_staff');
    DB::select("SELECT set_config('app.staff_id', ?, true)", [$admin]);
    $id = '';
    try {
        $state = escSqlState(function () use ($numbers, &$id): void {
            DB::select("SELECT access.record_step_up('sla.policy_publish', NULL)");
            $id = (string) DB::scalar(
                "SELECT sla.publish_policy_version(NULL, 'standard', ?::jsonb, 'Synthetic: a tighter ladder for the test.', NULL)",
                [json_encode($numbers)],
            );
        });
    } finally {
        DB::statement('RESET ROLE');
    }

    return $state === 'none' ? $id : $state;
}

describe('a ladder configured in the SLA policy (D06, issue #280)', function () {
    beforeEach(function () {
        $this->admin = escStaff('E Administrator Esc', 'administrator', 'region');
        $this->version = escPublish($this->admin, [
            'half_time_pct' => 30, 'at_risk_pct' => 60, 'late_days' => 2,
            'hold_overdue_working_days' => 0, 'no_action_working_days' => 1,
        ]);
        // Registered at local 2026-09-11 10:00, due 2026-10-02 23:59:59:
        // 30 % is used at about 2026-09-17 21:24 and 60 % at about 2026-09-24 08:48.
        $this->ladder = escCase($this->office);
    });

    it('starts the clock on the new version, and seeds the old ones with the former constants', function () {
        expect(DB::scalar("SELECT policy_version_id FROM sla.case_clocks WHERE case_id = ? AND kind = 'resolution'", [$this->ladder]))
            ->toBe($this->version)
            ->and((array) DB::selectOne(
                "SELECT v.half_time_pct, v.late_days, v.hold_overdue_working_days, v.no_action_working_days
                 FROM sla.case_clocks k JOIN sla.sla_policy_versions v ON v.id = k.policy_version_id
                 WHERE k.case_id = ? AND k.kind = 'resolution'",
                [$this->case],
            ))->toBe(['half_time_pct' => 50, 'late_days' => 7, 'hold_overdue_working_days' => 3, 'no_action_working_days' => 3]);
    });

    it('reminds at the policy half-time share and alerts at its at-risk share', function () {
        expect(escAt($this->ladder, '2026-09-17 21:10'))->toBe(0)
            ->and(escEvents($this->ladder))->toBe([])
            ->and(escAt($this->ladder, '2026-09-17 21:40'))->toBe(0)
            ->and(array_map(fn (object $e): string => $e->reason, escEvents($this->ladder)))->toBe(['half_time'])
            ->and(escAt($this->ladder, '2026-09-24 08:30'))->toBe(0)
            ->and(escAt($this->ladder, '2026-09-24 09:10'))->toBe(1)
            ->and(array_map(fn (object $e): array => [$e->level, $e->reason], escEvents($this->ladder)))
            ->toBe([[0, 'half_time'], [1, 'at_risk']]);
    });

    it('keeps a running clock on the numbers it started with', function () {
        expect(escAt($this->case, '2026-09-21 10:00'))->toBe(0)
            ->and(escEvents($this->case))->toBe([])
            ->and(escAt($this->case, '2026-09-25 10:00'))->toBe(0)
            ->and(escEvents($this->case)[0]->reason)->toBe('half_time');
    });

    it('goes to L3 once breached by more than the policy late days', function () {
        escReply($this->ladder, $this->officer, '2026-10-01 10:00');

        expect(escAt($this->ladder, '2026-10-03 01:00'))->toBe(2)
            ->and(escAt($this->ladder, '2026-10-04 23:30'))->toBe(2)
            ->and(escAt($this->ladder, '2026-10-05 00:30'))->toBe(3)
            ->and(escEvents($this->ladder)[1]->reason)->toBe('breach_over_7_days');
    });

    it('alerts the office head after the policy working days at L1 with no staff action', function () {
        escAt($this->ladder, '2026-09-24 09:10');
        $edge = (string) DB::scalar("SELECT sla.add_working_days('2026-09-24', 1)::text");
        $next = CarbonImmutable::parse($edge)->addDay()->toDateString();

        expect(escAt($this->ladder, $edge.' 23:00'))->toBe(1)
            ->and(escAt($this->ladder, $next.' 00:30'))->toBe(2)
            ->and(escEvents($this->ladder)[1]->reason)->toBe('l1_no_action');
    });

    it('alerts the supervisor once a hold review date is passed by the policy working days', function () {
        escMove($this->ladder, 'on_hold', '2026-09-15 10:00');
        DB::insert(
            "INSERT INTO cases.holds (case_id, reason_code, message_id, review_on, placed_by, placed_at)
             VALUES (?, 'court_case', (SELECT messaging.append(c, 'staff', ?::uuid, 'supervisor', 'Synthetic: a court is hearing it.', 'en', NULL) FROM cases.cases c WHERE c.id = ?), '2026-09-25', ?, ?)",
            [$this->ladder, $this->supervisor, $this->ladder, $this->supervisor, escUtc('2026-09-15 10:00')],
        );

        expect(escAt($this->ladder, '2026-09-25 23:00'))->toBe(0)
            ->and(escAt($this->ladder, '2026-09-26 00:30'))->toBe(1)
            ->and(escEvents($this->ladder)[0]->reason)->toBe('hold_review_overdue');
    });

    it('publishes the ladder numbers, copies those not given, and records them in the audit log', function () {
        $next = escPublish($this->admin, ['late_days' => 5]);

        expect((array) DB::selectOne(
            'SELECT version, half_time_pct, at_risk_pct, late_days, hold_overdue_working_days, no_action_working_days FROM sla.sla_policy_versions WHERE id = ?',
            [$next],
        ))->toBe(['version' => 3, 'half_time_pct' => 30, 'at_risk_pct' => 60, 'late_days' => 5, 'hold_overdue_working_days' => 0, 'no_action_working_days' => 1])
            ->and(DB::scalar(
                "SELECT data->'numbers'->>'late_days' FROM audit.events WHERE action = 'sla.policy_published' AND subject = ?",
                ['sla.sla_policy_versions:'.$next],
            ))->toBe('5');
    });

    it('refuses ladder numbers out of range, or a reminder not below the at-risk share', function (array $numbers) {
        expect(escPublish($this->admin, $numbers))->toBe('23514');
    })->with([
        'half time at the at-risk share' => [['half_time_pct' => 60]],
        'half time above it' => [['half_time_pct' => 70, 'at_risk_pct' => 65]],
        'half time 0' => [['half_time_pct' => 0]],
        'late days 0' => [['late_days' => 0]],
        'late days 91' => [['late_days' => 91]],
        'hold days below 0' => [['hold_overdue_working_days' => -1]],
        'hold days 31' => [['hold_overdue_working_days' => 31]],
        'no-action days 0' => [['no_action_working_days' => 0]],
        'no-action days 31' => [['no_action_working_days' => 31]],
    ]);

    it('refuses an unknown number', function () {
        expect(escPublish($this->admin, ['ladder_days' => 3]))->toBe('22023');
    });
});
