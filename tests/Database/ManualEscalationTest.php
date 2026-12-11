<?php

use App\Actions\Sla\EscalateManually;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Models\StaffUser;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Manual escalation (issue #194; sla-escalation.md §5; Q65). Synthetic
| staff, cases and texts only. The case's lead office is A; it is under
| investigation, registered at the test's start, so its resolution clock
| runs and no automatic rule wants a step yet.
*/

const ME_OFFICE_A = '00000000-0000-7000-8000-0000000008a1';
const ME_OFFICE_B = '00000000-0000-7000-8000-0000000008b1';
const ME_REASON = 'Synthetic: the land office has not answered for two weeks.';

/** A staff member with one role, scoped to one office or to the region (null). */
function meStaff(string $name, string $role, ?string $office = null): StaffUser
{
    $id = test()->staff($name);
    meGrant($id, $role, $office);
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, $office]);

    return StaffUser::query()->findOrFail($id);
}

function meGrant(string $staffId, string $role, ?string $office = null): void
{
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$staffId, $role, $office === null ? 'region' : 'office', $office, test()->granter, test()->approver],
    );
}

function meEscalate(StaffUser $user, ?string $case = null, string $reason = ME_REASON): int
{
    return (new EscalateManually)->handle($user, $case ?? test()->case, $reason, '192.0.2.40');
}

/** Move a case to a state, as the state machine would. */
function meMove(string $case, string $state): void
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update(
        'UPDATE cases.cases SET state = ?, state_changed_at = now(), closure_reason = ?, closed_at = ? WHERE id = ?',
        [$state, $state === 'closed' ? 'resolved' : null, $state === 'closed' ? now() : null, $case],
    );
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
}

function meLevel(?string $case = null): int
{
    return (int) DB::scalar('SELECT escalation_level FROM cases.cases WHERE id = ?', [$case ?? test()->case]);
}

/** One automatic ladder step, $seconds after the test's start; the case's level after it. */
function meAutomatic(int $seconds, ?string $case = null): int
{
    return (int) DB::scalar('SELECT sla.escalate_at(?::uuid, now() + make_interval(secs => ?))', [$case ?? test()->case, $seconds]);
}

/** An automatic event, $seconds after the test's start, and the case's level after it. */
function meStep(int $from, int $level, string $trigger, string $reason, int $seconds): void
{
    DB::insert(
        'INSERT INTO sla.escalation_events (case_id, from_level, level, trigger, reason, occurred_at) VALUES (?, ?, ?, ?, ?, now() + make_interval(secs => ?))',
        [test()->case, $from, $level, $trigger, $reason, $seconds],
    );
    DB::update('UPDATE cases.cases SET escalation_level = ? WHERE id = ?', [$level, test()->case]);
}

/** @return list<string> who an event alerted, as name:at_level */
function meAlerted(string $eventId): array
{
    return array_map(fn (object $r): string => $r->name.':'.$r->at_level, DB::select(
        'SELECT s.name, a.at_level FROM sla.escalation_alerts a JOIN access.staff_users s ON s.id = a.staff_id WHERE a.event_id = ? ORDER BY s.name',
        [$eventId],
    ));
}

function meLastEvent(): object
{
    // Steps in one test share a moment; the audit chain keeps their order.
    $event = DB::selectOne(
        "SELECT e.* FROM sla.escalation_events e JOIN audit.events a ON a.subject = 'sla.escalation_events:' || e.id::text
         WHERE e.case_id = ? AND e.trigger = 'manual' ORDER BY a.id DESC LIMIT 1",
        [test()->case],
    );
    assert(is_object($event));

    return $event;
}

/** The SQLSTATE of a statement, run in its own savepoint; '' when it passes. */
function meState(string $sql, array $bindings = [], ?string $role = null): string
{
    DB::beginTransaction();
    try {
        if ($role !== null) {
            DB::statement('SET LOCAL ROLE '.$role);
        }
        DB::statement($sql, $bindings);
        DB::rollBack();

        return '';
    } catch (QueryException $e) {
        DB::rollBack();

        return (string) $e->getCode();
    }
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Me');
    $this->approver = $this->staff('Approver Me');
    foreach ([ME_OFFICE_A => 'OFF-ME-A', ME_OFFICE_B => 'OFF-ME-B'] as $id => $code) {
        DB::insert("INSERT INTO directory.offices (id, code, name) VALUES (?, ?, 'Synthetic office')", [$id, $code]);
    }
    $this->case = $this->case('GMS-2019-001701', ME_OFFICE_A);
    meMove($this->case, 'investigation');
    $this->officer = meStaff('A Officer Me', 'case_officer', ME_OFFICE_A);
    $this->supervisor = meStaff('B Supervisor Me', 'supervisor', ME_OFFICE_A);
    $this->head = meStaff('C Office Head Me', 'office_head', ME_OFFICE_A);
    $this->l3 = meStaff('D Grievance Head Me', 'grievance_office_head');
});

it('raises the case one level, alerts that level, and keeps who did it and why', function () {
    expect(meEscalate($this->officer, reason: "  \n".ME_REASON."\n "))->toBe(1)
        ->and(meLevel())->toBe(1);

    $event = meLastEvent();
    expect([$event->from_level, $event->level, $event->trigger, $event->reason])->toBe([0, 1, 'manual', 'manual'])
        ->and($event->clock_id)->toBe(DB::scalar("SELECT id FROM sla.case_clocks WHERE case_id = ? AND kind = 'resolution' AND stopped_at IS NULL", [$this->case]))
        ->and(meAlerted($event->id))->toBe(['B Supervisor Me:1'])
        ->and((array) DB::selectOne('SELECT reason, escalated_by, escalated_role FROM sla.manual_escalations WHERE event_id = ?', [$event->id]))
        ->toBe(['reason' => ME_REASON, 'escalated_by' => $this->officer->id, 'escalated_role' => 'case_officer']);

    $audit = DB::selectOne("SELECT actor_kind, actor_ref, actor_role, case_id, subject, data, source_ip::text AS ip FROM audit.events WHERE action = 'sla.escalated_manually'");
    expect((array) $audit)->toBe([
        'actor_kind' => 'staff', 'actor_ref' => $this->officer->id, 'actor_role' => 'case_officer', 'case_id' => $this->case,
        'subject' => 'sla.escalation_events:'.$event->id, 'data' => '{"level": 1, "alerted": 1, "from_level": 0}', 'ip' => '192.0.2.40/32',
    ]);
});

it('goes above both the case and the person: an officer to L1, a supervisor to L2, an office head to L3', function () {
    expect(meEscalate($this->supervisor))->toBe(2)
        ->and(meAlerted(meLastEvent()->id))->toBe(['C Office Head Me:2']);

    expect(meEscalate($this->officer))->toBe(3)
        ->and(meAlerted(meLastEvent()->id))->toBe(['D Grievance Head Me:3'])
        ->and(meLevel())->toBe(3);

    expect(fn () => meEscalate($this->officer))->toThrow(TransitionNotAllowed::class)
        ->and(DB::scalar("SELECT count(*) FROM sla.escalation_events WHERE trigger = 'manual'"))->toBe(2);
});

it('lets an office head go straight to L3, and no further', function () {
    expect(meEscalate($this->head))->toBe(3)
        ->and(meAlerted(meLastEvent()->id))->toBe(['D Grievance Head Me:3'])
        ->and(fn () => meEscalate($this->head))->toThrow(TransitionNotAllowed::class);
});

it('lets the office head at L2 raise the case to L3', function () {
    meStep(0, 2, 'breach', 'breach_with_reply', 0);

    expect(meEscalate($this->head))->toBe(3)
        ->and(meLastEvent()->from_level)->toBe(2);
});

it('lets only the staff who handle cases escalate, and records their most senior role', function () {
    foreach (['translator', 'appellate_officer', 'grievance_office_head', 'dpo', 'auditor'] as $role) {
        expect(fn () => meEscalate(meStaff("Other {$role}", $role)))->toThrow(TransitionRefused::class);
    }
    expect(meLevel())->toBe(0);

    foreach (['triage_officer', 'independent_queue_handler'] as $i => $role) {
        expect(meEscalate(meStaff("Staff {$role}", $role)))->toBe(1)
            ->and(DB::scalar('SELECT escalated_role FROM sla.manual_escalations WHERE event_id = ?', [meLastEvent()->id]))->toBe($role);
        meStep(1, 0, 'reset', 'left_breach', $i + 1);
    }

    $both = meStaff('Officer And Supervisor Me', 'case_officer', ME_OFFICE_A);
    meGrant($both->id, 'supervisor', ME_OFFICE_A);
    expect(meEscalate($both))->toBe(2)
        ->and(DB::scalar('SELECT escalated_role FROM sla.manual_escalations WHERE event_id = ?', [meLastEvent()->id]))->toBe('supervisor');

    $senior = meStaff('Supervisor And Head Me', 'supervisor', ME_OFFICE_A);
    meGrant($senior->id, 'office_head', ME_OFFICE_A);
    meStep(2, 0, 'reset', 'left_breach', 10);
    expect(meEscalate($senior))->toBe(3)
        ->and(DB::scalar('SELECT escalated_role FROM sla.manual_escalations WHERE event_id = ?', [meLastEvent()->id]))->toBe('office_head');
});

it('works only on a case the person can see', function () {
    $elsewhere = meStaff('Officer B Me', 'case_officer', ME_OFFICE_B);
    $excluded = meStaff('Supervisor Excluded Me', 'supervisor');
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $excluded->id]);

    expect(fn () => meEscalate($elsewhere))->toThrow(CaseNotFound::class)
        ->and(fn () => meEscalate($excluded))->toThrow(CaseNotFound::class)
        ->and(meLevel())->toBe(0);
});

it('skips an excluded supervisor and alerts the next level up', function () {
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $this->supervisor->id]);

    expect(meEscalate($this->officer))->toBe(1);

    $event = meLastEvent()->id;
    expect(meAlerted($event))->toBe(['C Office Head Me:2'])
        ->and(DB::select('SELECT staff_id, at_level FROM sla.escalation_skips WHERE event_id = ?', [$event]))
        ->toEqual([(object) ['staff_id' => $this->supervisor->id, 'at_level' => 1]])
        ->and(DB::scalar("SELECT data FROM audit.events WHERE action = 'sla.escalated_manually'"))->toBe('{"level": 1, "alerted": 1, "from_level": 0}');
});

it('escalates a case while its resolution clock runs, paused or not', function (string $state) {
    meMove($this->case, $state);

    expect(meEscalate($this->officer))->toBe(1);
})->with(['registered', 'triage', 'assigned', 'awaiting_citizen', 'on_hold']);

it('never escalates a case whose resolution clock has stopped', function (string $state) {
    meMove($this->case, $state);

    expect(fn () => meEscalate($this->officer))->toThrow(TransitionNotAllowed::class)
        ->and(DB::scalar('SELECT count(*) FROM sla.manual_escalations'))->toBe(0);
})->with(['resolved', 'closed']);

it('needs a reason of 10 to 2000 characters', function (string $reason) {
    expect(fn () => meEscalate($this->officer, reason: $reason))->toThrow(InvalidArgumentException::class)
        ->and(meLevel())->toBe(0)
        ->and(DB::scalar('SELECT count(*) FROM sla.escalation_events'))->toBe(0);
})->with([
    'blank' => [" \t\n"],
    'nine characters' => ["  123456789\n"],
    'too long' => [str_repeat('a', 2001)],
]);

it('takes a reason of exactly 10 or 2000 characters', function () {
    meEscalate($this->officer, reason: '  1234567890 ');
    meEscalate($this->officer, reason: str_repeat('ሀ', 2000));

    expect(DB::select('SELECT char_length(m.reason) AS n FROM sla.manual_escalations m JOIN sla.escalation_events e ON e.id = m.event_id ORDER BY e.level'))
        ->toEqual([(object) ['n' => 10], (object) ['n' => 2000]]);
});

it('keeps a manual step while the resolution clock runs, where an automatic one is reset', function () {
    meStep(0, 1, 'threshold', 'at_risk', -120);
    expect(meAutomatic(-60))->toBe(0)
        ->and(DB::scalar("SELECT reason FROM sla.escalation_events WHERE trigger = 'reset'"))->toBe('left_breach');

    meEscalate($this->officer);
    expect(meAutomatic(120))->toBe(1)
        ->and(meAutomatic(180))->toBe(1)
        ->and(DB::scalar("SELECT count(*) FROM sla.escalation_events WHERE trigger = 'reset'"))->toBe(1);

    // the ladder still climbs above it
    expect(meAutomatic(30 * 86400))->toBe(3)
        ->and(meAutomatic(30 * 86400 + 60))->toBe(3);
});

it('resets the case once the resolution clock stops', function () {
    meEscalate($this->officer);
    meMove($this->case, 'closed');

    expect(meAutomatic(60))->toBe(0)
        ->and(DB::scalar("SELECT reason FROM sla.escalation_events WHERE trigger = 'reset'"))->toBe('left_breach');
});

it('no longer holds a manual step that a reset came after', function () {
    meEscalate($this->officer);
    meStep(1, 0, 'reset', 'left_breach', 1);
    meStep(0, 1, 'threshold', 'at_risk', 2);

    expect(meAutomatic(60))->toBe(0);
});

it('holds a manual step made at the moment of a reset', function () {
    meStep(0, 1, 'threshold', 'at_risk', 0);
    meStep(1, 0, 'reset', 'left_breach', 0);
    meEscalate($this->officer);

    expect(meAutomatic(60))->toBe(1);
});

it('never changes or deletes a manual escalation, even for the owner', function () {
    meEscalate($this->officer);
    $event = meLastEvent()->id;

    expect(meState("UPDATE sla.manual_escalations SET reason = 'Synthetic: another reason.' WHERE event_id = ?", [$event]))->toBe('55000')
        ->and(meState('UPDATE sla.manual_escalations SET reason = NULL WHERE event_id = ?', [$event]))->toBe('55000')
        ->and(meState('UPDATE sla.manual_escalations SET escalated_by = ? WHERE event_id = ?', [$this->supervisor->id, $event]))->toBe('55000')
        ->and(meState("UPDATE sla.manual_escalations SET escalated_role = 'supervisor' WHERE event_id = ?", [$event]))->toBe('55000')
        ->and(meState('DELETE FROM sla.manual_escalations WHERE event_id = ?', [$event]))->toBe('55000');

    $other = (string) DB::scalar(
        "INSERT INTO sla.escalation_events (case_id, from_level, level, trigger, reason) VALUES (?, 1, 2, 'manual', 'manual') RETURNING id",
        [$this->case],
    );
    expect(meState('UPDATE sla.manual_escalations SET event_id = ? WHERE event_id = ?', [$other, $event]))->toBe('55000');
});

it('keeps a manual step whole in the tables themselves', function () {
    $insert = "INSERT INTO sla.escalation_events (case_id, from_level, level, trigger, reason) VALUES (?, ?, ?, 'manual', ?)";
    $event = (string) DB::scalar(
        "INSERT INTO sla.escalation_events (case_id, from_level, level, trigger, reason) VALUES (?, 0, 1, 'manual', 'manual') RETURNING id",
        [$this->case],
    );
    $note = 'INSERT INTO sla.manual_escalations (event_id, reason, escalated_by, escalated_role) VALUES (?, ?, ?, ?)';

    expect(meState($insert, [$this->case, 0, 0, 'manual']))->toBe('23514')
        ->and(meState($insert, [$this->case, 0, 1, 'at_risk']))->toBe('23514')
        ->and(meState("INSERT INTO sla.escalation_events (case_id, from_level, level, trigger, reason) VALUES (?, 0, 1, 'threshold', 'manual')", [$this->case]))->toBe('23514')
        ->and(meState($insert, [$this->case, 2, 3, 'manual']))->toBe('')
        ->and(meState($note, [$event, ' 123456789 ', $this->officer->id, 'case_officer']))->toBe('23514')
        ->and(meState($note, [$event, str_repeat('a', 2001), $this->officer->id, 'case_officer']))->toBe('23514')
        ->and(meState($note, [$event, '1234567890', $this->officer->id, 'case_officer']))->toBe('');
});

it('clears the reasons when the case is tombstoned, and takes no more steps', function () {
    meEscalate($this->officer);
    meMove($this->case, 'closed');
    DB::update("UPDATE cases.cases SET filer_ref = NULL, description = NULL, description_language = NULL, incident_date = NULL,
        woreda_id = NULL, kebele_id = NULL, map_point = NULL, notice_tag = NULL, flags = '{}', tombstoned_at = now() WHERE id = ?", [$this->case]);

    expect(DB::select('SELECT reason, escalated_role FROM sla.manual_escalations'))
        ->toEqual([(object) ['reason' => null, 'escalated_role' => 'case_officer']])
        ->and(fn () => meEscalate($this->supervisor))->toThrow(CaseNotFound::class);
});

it('shows manual escalations only to staff who can see the case, and to no other role', function () {
    meEscalate($this->officer);
    $elsewhere = meStaff('Officer B2 Me', 'case_officer', ME_OFFICE_B);
    $count = fn (StaffUser $user): int => test()->asRole('gms_staff', $user->id, fn () => (int) DB::scalar('SELECT count(*) FROM sla.manual_escalations'));

    expect($count($this->supervisor))->toBe(1)
        ->and($count($elsewhere))->toBe(0);

    foreach (['gms_citizen', 'gms_worker', 'gms_report', 'gms_audit'] as $role) {
        expect(meState('SELECT * FROM sla.manual_escalations', role: $role))->toBe('42501')
            ->and(meState('SELECT sla.escalate_manually(?::uuid, ?, NULL)', [$this->case, ME_REASON], $role))->toBe('42501');
    }

    expect(meState('SELECT sla.manual_step_stands(?::uuid)', [$this->case], 'gms_staff'))->toBe('42501')
        ->and(meState('SELECT sla.manual_step_stands(?::uuid)', [$this->case], 'gms_worker'))->toBe('42501')
        ->and(meState('INSERT INTO sla.manual_escalations (event_id, reason, escalated_by, escalated_role) VALUES (?, ?, ?, ?)',
            [meLastEvent()->id, ME_REASON, $this->officer->id, 'case_officer'], 'gms_staff'))->toBe('42501')
        ->and(DB::scalar("SELECT relforcerowsecurity FROM pg_class WHERE oid = 'sla.manual_escalations'::regclass"))->toBeTrue()
        ->and(array_map(fn (object $r): string => $r->grantee.':'.$r->privilege_type, DB::select(
            "SELECT grantee, privilege_type FROM information_schema.role_table_grants
             WHERE table_schema = 'sla' AND table_name = 'manual_escalations' AND grantee <> 'gms_owner' ORDER BY grantee, privilege_type"
        )))->toBe(['gms_staff:SELECT']);
});
