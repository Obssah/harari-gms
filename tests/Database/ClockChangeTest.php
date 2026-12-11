<?php

use App\Actions\Sla\ConfirmClockChange;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Models\StaffUser;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| A supervisor confirms a clock change (issue #198; sla-escalation.md
| §2.3; Q67). Synthetic staff, cases, categories and policies only. The
| case's lead office is A; it is in investigation, registered at the
| test's start under the region's standard policy (21 days).
*/

const CCC_OFFICE_A = '00000000-0000-7000-8000-000000000ca1';
const CCC_OFFICE_B = '00000000-0000-7000-8000-000000000cb1';
const CCC_CATEGORY = '00000000-0000-7000-8000-000000000cc1';
const CCC_LATE_CATEGORY = '00000000-0000-7000-8000-000000000cc2';
const CCC_REASON = 'Synthetic: triage found the water supply is cut off.';

/** A staff member with one role, scoped to one office or to the region (null). */
function cccStaff(string $name, string $role, ?string $office = null): StaffUser
{
    $id = test()->staff($name);
    cccGrant($id, $role, $office);
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, $office]);

    return StaffUser::query()->findOrFail($id);
}

function cccGrant(string $staffId, string $role, ?string $office = null): void
{
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$staffId, $role, $office === null ? 'region' : 'office', $office, test()->granter, test()->approver],
    );
}

function cccConfirm(StaffUser $user, ?string $case = null, string $reason = CCC_REASON): string
{
    return (new ConfirmClockChange)->handle($user, $case ?? test()->case, $reason, '192.0.2.60');
}

/** Move a case to a state, as the state machine would. */
function cccMove(string $case, string $state): void
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update(
        'UPDATE cases.cases SET state = ?, state_changed_at = now(), closure_reason = ?, closed_at = ? WHERE id = ?',
        [$state, $state === 'closed' ? 'resolved' : null, $state === 'closed' ? now() : null, $case],
    );
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
}

/** The case's clock of a kind (the running one, or else the latest), with its times as text. */
function cccClock(string $kind, ?string $case = null): object
{
    $clock = DB::selectOne(
        'SELECT id, policy_version_id, started_at::text AS started_at, original_due_at::text AS original_due_at, due_at::text AS due_at,
                extension_days, paused_seconds, stopped_at IS NOT NULL AS stopped
         FROM sla.case_clocks WHERE case_id = ? AND kind = ? ORDER BY generation DESC LIMIT 1',
        [$case ?? test()->case, $kind],
    );
    assert(is_object($clock));

    return $clock;
}

/** The deadline sla.deadline gives a clock with these days and closed pauses, as text. */
function cccDeadline(object $clock, int $days, string $paused = '{}', bool $working = false): string
{
    return (string) DB::scalar('SELECT sla.deadline(?::timestamptz, ?, ?, ?::tstzmultirange)::text', [$clock->started_at, $working, $days, $paused]);
}

/** The region's default version 1 of a priority. */
function cccDefault(string $priority): string
{
    return (string) DB::scalar(
        'SELECT v.id FROM sla.sla_policy_versions v JOIN sla.sla_policies p ON p.id = v.policy_id
         WHERE p.category_id IS NULL AND p.priority = ? AND v.version = 1',
        [$priority],
    );
}

/** A version of a category's standard policy, with its resolution and first-response days, published at now() + $offset. */
function cccVersion(string $category, int $version, int $resolutionDays, string $offset, int $firstResponseDays = 3): string
{
    DB::insert("INSERT INTO sla.sla_policies (category_id, priority) VALUES (?, 'standard') ON CONFLICT DO NOTHING", [$category]);

    return (string) DB::scalar(
        "INSERT INTO sla.sla_policy_versions (policy_id, version, ack_paper_working_days, first_response_working_days, resolution_days,
            appeal_days, rating_window_days, transfer_cap, no_reply_days_with_channel, no_reply_days_without_channel, reopen_days,
            at_risk_pct, extension_max_days, extension_max_count, created_at)
         SELECT p.id, ?, 3, ?, ?, 30, 14, 2, 14, 28, 90, 75, 21, 2, now() + ?::interval
         FROM sla.sla_policies p WHERE p.category_id = ? AND p.priority = 'standard'
         RETURNING id",
        [$version, $firstResponseDays, $resolutionDays, $offset, $category],
    );
}

function cccCaseVersion(?string $case = null): string
{
    return (string) DB::scalar('SELECT sla_policy_version_id FROM cases.cases WHERE id = ?', [$case ?? test()->case]);
}

/** The SQLSTATE of a statement, run in its own savepoint; '' when it passes. */
function cccState(string $sql, array $bindings = [], ?string $role = null): string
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
    $this->granter = $this->staff('Granter Ccc');
    $this->approver = $this->staff('Approver Ccc');
    foreach ([CCC_OFFICE_A => 'OFF-CCC-A', CCC_OFFICE_B => 'OFF-CCC-B'] as $id => $code) {
        DB::insert("INSERT INTO directory.offices (id, code, name) VALUES (?, ?, 'Synthetic office')", [$id, $code]);
    }
    // Cases and policies point at real categories (Q98).
    foreach ([CCC_CATEGORY => 'ccc_water', CCC_LATE_CATEGORY => 'ccc_roads'] as $id => $key) {
        DB::insert("INSERT INTO config.categories (id, key, name) VALUES (?, ?, 'Synthetic category')", [$id, $key]);
    }
    $this->case = $this->case('GMS-2019-001901', CCC_OFFICE_A);
    cccMove($this->case, 'investigation');
    $this->officer = cccStaff('Officer Ccc', 'case_officer', CCC_OFFICE_A);
    $this->supervisor = cccStaff('Supervisor Ccc', 'supervisor', CCC_OFFICE_A);
});

it('moves an urgent case to the urgent policy and recomputes its clock from the start', function () {
    $before = cccClock('resolution');
    expect($before->policy_version_id)->toBe(cccDefault('standard'))
        ->and($before->original_due_at)->toBe(cccDeadline($before, 21));

    DB::update('UPDATE cases.cases SET is_urgent = true WHERE id = ?', [$this->case]);
    $change = cccConfirm($this->supervisor, reason: "  \n".CCC_REASON."\n ");

    $after = cccClock('resolution');
    expect(cccCaseVersion())->toBe(cccDefault('urgent'))
        ->and([$after->id, $after->policy_version_id, $after->started_at, $after->stopped])
        ->toBe([$before->id, cccDefault('urgent'), $before->started_at, false])
        ->and($after->original_due_at)->toBe(cccDeadline($before, 5))
        ->and($after->due_at)->toBe($after->original_due_at)
        ->and(DB::scalar("SELECT count(*) FROM sla.case_clocks WHERE case_id = ? AND kind = 'resolution'", [$this->case]))->toBe(1)
        ->and(cccState('UPDATE cases.cases SET sla_policy_version_id = ? WHERE id = ?', [cccDefault('standard'), $this->case]))->toBe('55000')
        ->and((array) DB::selectOne('SELECT id, case_id, from_version_id, to_version_id, reason, confirmed_by, confirmed_role FROM sla.policy_changes'))
        ->toBe(['id' => $change, 'case_id' => $this->case, 'from_version_id' => cccDefault('standard'), 'to_version_id' => cccDefault('urgent'),
            'reason' => CCC_REASON, 'confirmed_by' => $this->supervisor->id, 'confirmed_role' => 'supervisor']);

    $events = DB::select(
        "SELECT action, actor_kind, actor_ref, actor_role, case_id, subject, data, source_ip::text AS ip FROM audit.events
         WHERE action = 'sla.clock_change_confirmed'"
    );
    expect(array_map(fn (object $e): array => (array) $e, $events))->toBe([
        ['action' => 'sla.clock_change_confirmed', 'actor_kind' => 'staff', 'actor_ref' => $this->supervisor->id, 'actor_role' => 'supervisor',
            'case_id' => $this->case, 'subject' => 'sla.policy_changes:'.$change, 'data' => '{}', 'ip' => '192.0.2.60/32'],
    ]);
});

it('lets the escalation ladder follow the new deadline', function () {
    DB::update('UPDATE cases.cases SET is_urgent = true WHERE id = ?', [$this->case]);
    $at = "SELECT sla.escalate_at(?::uuid, now() + interval '6 days')";

    expect((int) DB::scalar($at, [$this->case]))->toBe(0);

    cccConfirm($this->supervisor);
    expect((int) DB::scalar($at, [$this->case]))->toBe(3)
        ->and(DB::scalar('SELECT reason FROM sla.escalation_events WHERE case_id = ? AND level = 3', [$this->case]))->toBe('breach_without_reply');
});

it('takes the category\'s policy as it stood when the case was registered', function () {
    cccVersion(CCC_CATEGORY, 1, 25, '-2 days');
    $v2 = cccVersion(CCC_CATEGORY, 2, 30, '-1 day');
    cccVersion(CCC_CATEGORY, 3, 40, '1 hour');
    DB::update('UPDATE cases.cases SET category_id = ? WHERE id = ?', [CCC_CATEGORY, $this->case]);

    cccConfirm($this->supervisor);
    $clock = cccClock('resolution');
    expect(cccCaseVersion())->toBe($v2)
        ->and($clock->policy_version_id)->toBe($v2)
        ->and($clock->original_due_at)->toBe(cccDeadline($clock, 30));

    // The category has no urgent policy: the region's urgent one applies.
    DB::update('UPDATE cases.cases SET is_urgent = true WHERE id = ?', [$this->case]);
    cccConfirm($this->supervisor);
    expect(cccCaseVersion())->toBe(cccDefault('urgent'))
        ->and(cccClock('resolution')->original_due_at)->toBe(cccDeadline($clock, 5));

    // A category whose policy came after the case: the default stays.
    $late = $this->case('GMS-2019-001902', CCC_OFFICE_A);
    cccVersion(CCC_LATE_CATEGORY, 1, 10, '1 hour');
    DB::update('UPDATE cases.cases SET category_id = ? WHERE id = ?', [CCC_LATE_CATEGORY, $late]);
    expect(fn () => cccConfirm($this->supervisor, $late))->toThrow(TransitionNotAllowed::class)
        ->and(cccCaseVersion($late))->toBe(cccDefault('standard'));
});

it('keeps closed pauses and an approved extension, and counts an open pause when it ends', function () {
    $clock = cccClock('resolution');
    // Only the part of a pause after the clock's start counts.
    DB::insert("INSERT INTO sla.clock_pauses (clock_id, cause, from_at, to_at) VALUES (?, 'on_hold', now() - interval '1 day', now() + interval '2 days')", [$clock->id]);
    DB::select('SELECT sla.refresh_clock(?)', [$clock->id]);
    DB::update("UPDATE sla.case_clocks SET extension_days = 7, due_at = due_at + interval '7 days' WHERE id = ?", [$clock->id]);
    DB::insert("INSERT INTO sla.clock_pauses (clock_id, cause, from_at) VALUES (?, 'on_hold', now() + interval '3 days')", [$clock->id]);
    $closed = (string) DB::scalar("SELECT tstzmultirange(tstzrange(now(), now() + interval '2 days'))::text");
    $paused = cccClock('resolution')->paused_seconds;

    DB::update('UPDATE cases.cases SET is_urgent = true WHERE id = ?', [$this->case]);
    cccConfirm($this->supervisor);

    $after = cccClock('resolution');
    expect($after->original_due_at)->toBe(cccDeadline($clock, 5, $closed))
        ->and($after->due_at)->toBe((string) DB::scalar("SELECT (?::timestamptz + interval '7 days')::text", [$after->original_due_at]))
        ->and([$after->extension_days, $after->paused_seconds])->toBe([7, $paused])
        ->and($paused)->toBe(172800);

    DB::update("UPDATE sla.clock_pauses SET to_at = now() + interval '4 days' WHERE clock_id = ? AND to_at IS NULL", [$clock->id]);
    DB::select('SELECT sla.refresh_clock(?)', [$clock->id]);
    $both = (string) DB::scalar("SELECT tstzmultirange(tstzrange(now(), now() + interval '2 days'), tstzrange(now() + interval '3 days', now() + interval '4 days'))::text");
    expect(cccClock('resolution')->original_due_at)->toBe(cccDeadline($clock, 5, $both));
});

it('recomputes every running clock, and never a stopped one', function () {
    $assigned = $this->case('GMS-2019-001903', CCC_OFFICE_A);
    cccMove($assigned, 'assigned');
    $version = cccVersion(CCC_CATEGORY, 1, 30, '-1 day', 10);
    DB::update('UPDATE cases.cases SET category_id = ? WHERE id = ?', [CCC_CATEGORY, $assigned]);

    cccConfirm($this->supervisor, $assigned);
    $response = cccClock('first_response', $assigned);
    expect($response->policy_version_id)->toBe($version)
        ->and($response->original_due_at)->toBe(cccDeadline($response, 10, working: true))
        ->and($response->original_due_at)->not->toBe(cccDeadline($response, 10))
        ->and(cccClock('resolution', $assigned)->policy_version_id)->toBe($version);

    $moved = $this->case('GMS-2019-001904', CCC_OFFICE_A);
    cccMove($moved, 'assigned');
    cccMove($moved, 'investigation');
    $stopped = cccClock('first_response', $moved);
    DB::update('UPDATE cases.cases SET is_urgent = true WHERE id = ?', [$moved]);
    cccConfirm($this->supervisor, $moved);
    expect($stopped->stopped)->toBeTrue()
        ->and((array) cccClock('first_response', $moved))->toBe((array) $stopped)
        ->and(cccClock('resolution', $moved)->policy_version_id)->toBe(cccDefault('urgent'));
});

it('lets a supervisor or someone above them confirm, on cases they can see', function () {
    DB::update('UPDATE cases.cases SET is_urgent = true WHERE id = ?', [$this->case]);
    $elsewhere = cccStaff('Supervisor B Ccc', 'supervisor', CCC_OFFICE_B);
    $excluded = cccStaff('Supervisor Excluded Ccc', 'supervisor');
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $excluded->id]);
    $triage = cccStaff('Triage Ccc', 'triage_officer');

    expect(fn () => cccConfirm($this->officer))->toThrow(TransitionRefused::class)
        ->and(fn () => cccConfirm($triage))->toThrow(TransitionRefused::class)
        ->and(fn () => cccConfirm($elsewhere))->toThrow(CaseNotFound::class)
        ->and(fn () => cccConfirm($excluded))->toThrow(CaseNotFound::class)
        ->and(cccCaseVersion())->toBe(cccDefault('standard'));

    $both = cccStaff('Head And Supervisor Ccc', 'office_head', CCC_OFFICE_A);
    cccGrant($both->id, 'supervisor', CCC_OFFICE_A);
    cccConfirm($both);

    DB::update('UPDATE cases.cases SET is_urgent = false WHERE id = ?', [$this->case]);
    cccConfirm(cccStaff('Office Head Ccc', 'office_head', CCC_OFFICE_A));
    DB::update('UPDATE cases.cases SET is_urgent = true WHERE id = ?', [$this->case]);
    cccConfirm(cccStaff('Grievance Head Ccc', 'grievance_office_head'));

    expect(array_column(DB::select('SELECT confirmed_role FROM sla.policy_changes ORDER BY confirmed_at'), 'confirmed_role'))
        ->toBe(['supervisor', 'office_head', 'grievance_office_head'])
        ->and(array_column(DB::select("SELECT actor_role FROM audit.events WHERE action = 'sla.clock_change_confirmed' ORDER BY id"), 'actor_role'))
        ->toBe(['supervisor', 'office_head', 'grievance_office_head'])
        ->and(cccCaseVersion())->toBe(cccDefault('urgent'));
});

it('needs a reason, a running resolution clock and a change to make', function () {
    expect(fn () => cccConfirm($this->supervisor))->toThrow(TransitionNotAllowed::class);

    DB::update('UPDATE cases.cases SET is_urgent = true WHERE id = ?', [$this->case]);
    expect(fn () => cccConfirm($this->supervisor, reason: " 123456789\n"))->toThrow(InvalidArgumentException::class)
        ->and(fn () => cccConfirm($this->supervisor, reason: str_repeat('a', 2001)))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->asRole('gms_staff', $this->supervisor->id, fn () => DB::scalar('SELECT sla.confirm_clock_change(?::uuid, NULL, NULL)', [$this->case])))
        ->toThrow(QueryException::class, 'the reason has 10 to 2000 characters')
        ->and(DB::scalar('SELECT count(*) FROM sla.policy_changes'))->toBe(0);

    cccConfirm($this->supervisor, reason: '1234567890');
    expect(fn () => cccConfirm($this->supervisor))->toThrow(TransitionNotAllowed::class);

    foreach (['resolved', 'closed'] as $i => $state) {
        $done = $this->case('GMS-2019-00191'.$i, CCC_OFFICE_A);
        cccMove($done, $state);
        DB::update('UPDATE cases.cases SET is_urgent = true WHERE id = ?', [$done]);
        expect(fn () => cccConfirm($this->supervisor, $done))->toThrow(TransitionNotAllowed::class)
            ->and(cccCaseVersion($done))->toBe(cccDefault('standard'));
    }

    // Registered before any policy was published: nothing to move to.
    $old = $this->case('GMS-2019-001913', CCC_OFFICE_A);
    DB::update("UPDATE cases.cases SET is_urgent = true, created_at = '2000-01-01' WHERE id = ?", [$old]);
    expect(fn () => cccConfirm($this->supervisor, $old))->toThrow(TransitionNotAllowed::class);
});

it('keeps a case\'s policy and its clocks otherwise as they were', function () {
    $clock = cccClock('resolution')->id;
    $urgent = cccDefault('urgent');

    DB::select("SELECT set_config('app.clock_change', 'off', true)");
    expect(cccState('UPDATE cases.cases SET sla_policy_version_id = ? WHERE id = ?', [$urgent, $this->case]))->toBe('55000')
        ->and(cccState('UPDATE sla.case_clocks SET policy_version_id = ? WHERE id = ?', [$urgent, $clock]))->toBe('55000')
        ->and(cccState("UPDATE sla.case_clocks SET original_due_at = original_due_at - interval '1 day', due_at = due_at - interval '1 day' WHERE id = ?", [$clock]))->toBe('55000');

    DB::select("SELECT set_config('app.clock_change', 'on', true)");
    expect(cccState('UPDATE cases.cases SET sla_policy_version_id = ? WHERE id = ?', [$urgent, $this->case]))->toBe('')
        ->and(cccState("UPDATE sla.case_clocks SET policy_version_id = ?, original_due_at = original_due_at - interval '1 day', due_at = due_at - interval '1 day' WHERE id = ?", [$urgent, $clock]))->toBe('')
        ->and(cccState("UPDATE sla.case_clocks SET policy_version_id = ?, started_at = started_at - interval '1 day' WHERE id = ?", [$urgent, $clock]))->toBe('55000')
        ->and(cccState('UPDATE sla.case_clocks SET policy_version_id = ?, extension_days = 1 WHERE id = ?', [$urgent, $clock]))->toBe('55000')
        ->and(cccState('UPDATE sla.case_clocks SET policy_version_id = ?, paused_seconds = 60 WHERE id = ?', [$urgent, $clock]))->toBe('55000')
        ->and(cccState('UPDATE sla.case_clocks SET policy_version_id = ?, generation = 2 WHERE id = ?', [$urgent, $clock]))->toBe('55000')
        ->and(cccState("UPDATE sla.case_clocks SET policy_version_id = ?, kind = 'appeal' WHERE id = ?", [$urgent, $clock]))->toBe('55000')
        ->and(cccState('UPDATE sla.case_clocks SET policy_version_id = ?, case_id = ? WHERE id = ?', [$urgent, $this->case('GMS-2019-001914', CCC_OFFICE_A), $clock]))->toBe('55000')
        ->and(cccState('DELETE FROM sla.case_clocks WHERE id = ?', [$clock]))->toBe('55000');

    cccMove($this->case, 'resolved');
    expect(cccState('UPDATE sla.case_clocks SET policy_version_id = ? WHERE id = ?', [$urgent, $clock]))->toBe('55000');
    DB::select("SELECT set_config('app.clock_change', 'off', true)");
});

it('never changes or deletes a clock change, and keeps it whole in the table itself', function () {
    DB::update('UPDATE cases.cases SET is_urgent = true WHERE id = ?', [$this->case]);
    $change = cccConfirm($this->supervisor);
    $standard = cccDefault('standard');

    expect(cccState("UPDATE sla.policy_changes SET reason = 'Synthetic: another reason.' WHERE id = ?", [$change]))->toBe('55000')
        ->and(cccState('UPDATE sla.policy_changes SET reason = NULL WHERE id = ?', [$change]))->toBe('55000')
        ->and(cccState('UPDATE sla.policy_changes SET to_version_id = from_version_id WHERE id = ?', [$change]))->toBe('55000')
        ->and(cccState('UPDATE sla.policy_changes SET from_version_id = to_version_id WHERE id = ?', [$change]))->toBe('55000')
        ->and(cccState('UPDATE sla.policy_changes SET confirmed_by = ? WHERE id = ?', [$this->officer->id, $change]))->toBe('55000')
        ->and(cccState("UPDATE sla.policy_changes SET confirmed_role = 'office_head' WHERE id = ?", [$change]))->toBe('55000')
        ->and(cccState('UPDATE sla.policy_changes SET confirmed_at = now() WHERE id = ?', [$change]))->toBe('55000')
        ->and(cccState('UPDATE sla.policy_changes SET case_id = ? WHERE id = ?', [$this->case('GMS-2019-001915', CCC_OFFICE_A), $change]))->toBe('55000')
        ->and(cccState('UPDATE sla.policy_changes SET id = gen_random_uuid() WHERE id = ?', [$change]))->toBe('55000')
        ->and(cccState('DELETE FROM sla.policy_changes WHERE id = ?', [$change]))->toBe('55000')
        ->and(cccState('UPDATE sla.policy_changes SET reason = reason WHERE id = ?', [$change]))->toBe('');

    $insert = 'INSERT INTO sla.policy_changes (case_id, from_version_id, to_version_id, reason, confirmed_by, confirmed_role) VALUES (?, ?, ?, ?, ?, ?)';
    expect(cccState($insert, [$this->case, $standard, $standard, CCC_REASON, $this->supervisor->id, 'supervisor']))->toBe('23514')
        ->and(cccState($insert, [$this->case, $standard, cccDefault('urgent'), ' 123456789 ', $this->supervisor->id, 'supervisor']))->toBe('23514')
        ->and(cccState($insert, [$this->case, $standard, cccDefault('urgent'), str_repeat('a', 2001), $this->supervisor->id, 'supervisor']))->toBe('23514')
        ->and(cccState($insert, [$this->case, $standard, cccDefault('urgent'), '1234567890', $this->supervisor->id, 'supervisor']))->toBe('');
});

it('clears the reasons when the case is tombstoned, and confirms no more', function () {
    DB::update('UPDATE cases.cases SET is_urgent = true WHERE id = ?', [$this->case]);
    cccConfirm($this->supervisor);
    cccMove($this->case, 'closed');
    DB::update("UPDATE cases.cases SET filer_ref = NULL, description = NULL, description_language = NULL, incident_date = NULL,
        woreda_id = NULL, kebele_id = NULL, map_point = NULL, notice_tag = NULL, flags = '{}', tombstoned_at = now() WHERE id = ?", [$this->case]);

    expect(DB::select('SELECT reason, confirmed_role FROM sla.policy_changes'))
        ->toEqual([(object) ['reason' => null, 'confirmed_role' => 'supervisor']])
        ->and(fn () => cccConfirm($this->supervisor))->toThrow(CaseNotFound::class);
});

it('shows clock changes only to staff who can see the case, and to no other role', function () {
    DB::update('UPDATE cases.cases SET is_urgent = true WHERE id = ?', [$this->case]);
    cccConfirm($this->supervisor);
    $elsewhere = cccStaff('Officer B Ccc', 'case_officer', CCC_OFFICE_B);
    $count = fn (StaffUser $user): int => test()->asRole('gms_staff', $user->id, fn () => (int) DB::scalar('SELECT count(*) FROM sla.policy_changes'));

    expect($count($this->officer))->toBe(1)
        ->and($count($elsewhere))->toBe(0);

    foreach (['gms_citizen', 'gms_worker', 'gms_report', 'gms_audit'] as $role) {
        expect(cccState('SELECT * FROM sla.policy_changes', role: $role))->toBe('42501')
            ->and(cccState('SELECT sla.confirm_clock_change(?::uuid, ?, NULL)', [$this->case, CCC_REASON], $role))->toBe('42501');
    }

    expect(cccState('SELECT sla.policy_version_at(NULL, true, now())', role: 'gms_staff'))->toBe('42501')
        ->and(cccState('SELECT sla.policy_version_at(NULL, true, now())', role: 'gms_worker'))->toBe('42501')
        ->and(cccState('INSERT INTO sla.policy_changes (case_id, from_version_id, to_version_id, reason, confirmed_by, confirmed_role) VALUES (?, ?, ?, ?, ?, ?)',
            [$this->case, cccDefault('standard'), cccDefault('urgent'), CCC_REASON, $this->supervisor->id, 'supervisor'], 'gms_staff'))->toBe('42501')
        ->and(DB::scalar("SELECT relforcerowsecurity FROM pg_class WHERE oid = 'sla.policy_changes'::regclass"))->toBeTrue()
        ->and(array_map(fn (object $r): string => $r->grantee.':'.$r->privilege_type, DB::select(
            "SELECT grantee, privilege_type FROM information_schema.role_table_grants
             WHERE table_schema = 'sla' AND table_name = 'policy_changes' AND grantee <> 'gms_owner' ORDER BY grantee, privilege_type"
        )))->toBe(['gms_staff:SELECT']);
});
