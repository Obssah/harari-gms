<?php

use App\Actions\Cases\ClearUrgent;
use App\Actions\Cases\SetUrgent;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Models\StaffUser;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| The urgent flag (issue #192; sla-escalation.md §2.4; Q64). Synthetic
| staff, cases and texts only. The case's lead office is A.
*/

const UG_OFFICE_A = '00000000-0000-7000-8000-0000000007a1';
const UG_OFFICE_B = '00000000-0000-7000-8000-0000000007b1';
const UG_REASON = 'Synthetic: the filer reports the water supply is cut off.';

/** A staff member with one role, scoped to one office or to the region (null). */
function ugStaff(string $name, string $role, ?string $office = null): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $role, $office === null ? 'region' : 'office', $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, $office]);

    return StaffUser::query()->findOrFail($id);
}

function ugSet(StaffUser $user, ?string $case = null, string $reason = UG_REASON): string
{
    return (new SetUrgent)->handle($user, $case ?? test()->case, $reason, '192.0.2.30');
}

function ugClear(StaffUser $user, ?string $case = null, string $reason = 'Synthetic: the supply is back, no longer urgent.'): string
{
    return (new ClearUrgent)->handle($user, $case ?? test()->case, $reason, '192.0.2.31');
}

/** Move a case to a state, as the state machine would. */
function ugMove(string $case, string $state): void
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update(
        'UPDATE cases.cases SET state = ?, state_changed_at = now(), closure_reason = ?, closed_at = ? WHERE id = ?',
        [$state, $state === 'closed' ? 'resolved' : null, $state === 'closed' ? now() : null, $case],
    );
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
}

function ugUrgent(?string $case = null): bool
{
    return (bool) DB::scalar('SELECT is_urgent FROM cases.cases WHERE id = ?', [$case ?? test()->case]);
}

/** The SQLSTATE of a statement, run in its own savepoint; '' when it passes. */
function ugState(string $sql, array $bindings = [], ?string $role = null): string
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
    $this->granter = $this->staff('Granter Ug');
    $this->approver = $this->staff('Approver Ug');
    foreach ([UG_OFFICE_A => 'OFF-UG-A', UG_OFFICE_B => 'OFF-UG-B'] as $id => $code) {
        DB::insert("INSERT INTO directory.offices (id, code, name) VALUES (?, ?, 'Synthetic office')", [$id, $code]);
    }
    $this->case = $this->case('GMS-2019-001601', UG_OFFICE_A);
    ugMove($this->case, 'investigation');
    $this->officer = ugStaff('Officer Ug', 'case_officer', UG_OFFICE_A);
    $this->supervisor = ugStaff('Supervisor Ug', 'supervisor', UG_OFFICE_A);
});

it('sets the flag with its reason, clears it with a supervisor, and audits both without text', function () {
    $set = ugSet($this->officer, reason: "  \n".UG_REASON."\n ");
    expect(ugUrgent())->toBeTrue();

    $cleared = ugClear($this->supervisor);
    expect(ugUrgent())->toBeFalse()
        ->and(array_map(fn (object $r): array => (array) $r, DB::select(
            'SELECT id, urgent, reason, changed_by, changed_role FROM cases.urgency_changes ORDER BY changed_at, id'
        )))->toBe([
            ['id' => $set, 'urgent' => true, 'reason' => UG_REASON, 'changed_by' => $this->officer->id, 'changed_role' => 'case_officer'],
            ['id' => $cleared, 'urgent' => false, 'reason' => 'Synthetic: the supply is back, no longer urgent.',
                'changed_by' => $this->supervisor->id, 'changed_role' => 'supervisor'],
        ]);

    $events = DB::select(
        "SELECT action, actor_kind, actor_ref, actor_role, case_id, subject, data, source_ip::text AS ip FROM audit.events
         WHERE action LIKE 'case.urgent_%' ORDER BY id"
    );
    expect(array_map(fn (object $e): array => (array) $e, $events))->toBe([
        ['action' => 'case.urgent_set', 'actor_kind' => 'staff', 'actor_ref' => $this->officer->id, 'actor_role' => 'case_officer',
            'case_id' => $this->case, 'subject' => 'cases.urgency_changes:'.$set, 'data' => '{}', 'ip' => '192.0.2.30/32'],
        ['action' => 'case.urgent_cleared', 'actor_kind' => 'staff', 'actor_ref' => $this->supervisor->id, 'actor_role' => 'supervisor',
            'case_id' => $this->case, 'subject' => 'cases.urgency_changes:'.$cleared, 'data' => '{}', 'ip' => '192.0.2.31/32'],
    ]);
});

it('lets triage, the officer and their seniors set the flag, and only a supervisor or above clear it', function () {
    $translator = ugStaff('Translator Ug', 'translator');
    $triage = ugStaff('Triage Ug', 'triage_officer');

    expect(fn () => ugSet($translator))->toThrow(TransitionRefused::class)
        ->and(ugUrgent())->toBeFalse();

    foreach (['triage_officer', 'case_officer', 'independent_queue_handler', 'supervisor', 'office_head', 'grievance_office_head'] as $role) {
        $change = ugSet(ugStaff("Setter {$role}", $role));
        expect(DB::scalar('SELECT changed_role FROM cases.urgency_changes WHERE id = ?', [$change]))->toBe($role);
        DB::update('UPDATE cases.cases SET is_urgent = false WHERE id = ?', [$this->case]);
    }

    ugSet($this->officer);
    expect(fn () => ugClear($this->officer))->toThrow(TransitionRefused::class)
        ->and(fn () => ugClear($triage))->toThrow(TransitionRefused::class)
        ->and(fn () => ugClear($translator))->toThrow(TransitionRefused::class)
        ->and(ugUrgent())->toBeTrue();

    foreach (['supervisor', 'office_head', 'grievance_office_head'] as $role) {
        $change = ugClear(ugStaff("Clearer {$role}", $role));
        expect(DB::scalar('SELECT changed_role FROM cases.urgency_changes WHERE id = ?', [$change]))->toBe($role)
            ->and(ugUrgent())->toBeFalse();
        DB::update('UPDATE cases.cases SET is_urgent = true WHERE id = ?', [$this->case]);
    }
});

it('records the most specific role of a person who holds two', function () {
    $both = ugStaff('Triage And Officer Ug', 'triage_officer');
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, 'case_officer', 'region', NULL, ?, ?)",
        [$both->id, test()->granter, test()->approver],
    );
    $senior = ugStaff('Supervisor And Head Ug', 'office_head');
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, 'supervisor', 'region', NULL, ?, ?)",
        [$senior->id, test()->granter, test()->approver],
    );

    $role = fn (string $change): string => (string) DB::scalar('SELECT changed_role FROM cases.urgency_changes WHERE id = ?', [$change]);
    expect($role(ugSet($both)))->toBe('triage_officer')
        ->and($role(ugClear($senior)))->toBe('supervisor')
        ->and($role(ugSet($senior)))->toBe('supervisor');
});

it('works only on a case the person can see', function () {
    $elsewhere = ugStaff('Officer B Ug', 'case_officer', UG_OFFICE_B);
    $excluded = ugStaff('Supervisor Excluded Ug', 'supervisor');
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $excluded->id]);

    expect(fn () => ugSet($elsewhere))->toThrow(CaseNotFound::class)
        ->and(fn () => ugSet($excluded))->toThrow(CaseNotFound::class);

    ugSet($this->officer);
    expect(fn () => ugClear($excluded))->toThrow(CaseNotFound::class)
        ->and(ugUrgent())->toBeTrue();
});

it('changes the flag on an open case', function (string $state) {
    ugMove($this->case, $state);

    ugSet($this->officer);
    expect(ugUrgent())->toBeTrue();
    ugClear($this->supervisor);
    expect(ugUrgent())->toBeFalse();
})->with(['registered', 'triage', 'assigned', 'awaiting_citizen', 'on_hold', 'pending_approval', 'appeal']);

it('never changes the flag once the case is resolved or closed', function (string $state) {
    ugMove($this->case, $state);
    expect(fn () => ugSet($this->officer))->toThrow(TransitionNotAllowed::class);

    DB::update('UPDATE cases.cases SET is_urgent = true WHERE id = ?', [$this->case]);
    expect(fn () => ugClear($this->supervisor))->toThrow(TransitionNotAllowed::class)
        ->and(DB::scalar('SELECT count(*) FROM cases.urgency_changes'))->toBe(0);
})->with(['resolved', 'closed']);

it('refuses to set the flag twice, or to clear a flag that is not set', function () {
    expect(fn () => ugClear($this->supervisor))->toThrow(TransitionNotAllowed::class);

    ugSet($this->officer);
    expect(fn () => ugSet($this->supervisor))->toThrow(TransitionNotAllowed::class)
        ->and(DB::scalar('SELECT count(*) FROM cases.urgency_changes'))->toBe(1);
});

it('needs a reason of 10 to 2000 characters', function (string $reason) {
    expect(fn () => ugSet($this->officer, reason: $reason))->toThrow(InvalidArgumentException::class)
        ->and(ugUrgent())->toBeFalse();

    DB::update('UPDATE cases.cases SET is_urgent = true WHERE id = ?', [$this->case]);
    expect(fn () => ugClear($this->supervisor, reason: $reason))->toThrow(InvalidArgumentException::class)
        ->and(ugUrgent())->toBeTrue()
        ->and(DB::scalar('SELECT count(*) FROM cases.urgency_changes'))->toBe(0);
})->with([
    'blank' => [" \t\n"],
    'nine characters' => ["  123456789\n"],
    'too long' => [str_repeat('a', 2001)],
]);

it('takes a reason of exactly 10 or 2000 characters', function () {
    ugSet($this->officer, reason: '  1234567890 ');
    ugClear($this->supervisor, reason: str_repeat('ሀ', 2000));

    expect(DB::select('SELECT char_length(reason) AS n FROM cases.urgency_changes ORDER BY changed_at, id'))
        ->toEqual([(object) ['n' => 10], (object) ['n' => 2000]]);
});

it('needs to know whether the case is urgent', function () {
    $code = test()->asRole('gms_staff', $this->officer->id, function () {
        try {
            DB::select('SELECT cases.set_urgent(?::uuid, NULL, ?, NULL)', [$this->case, UG_REASON]);

            return '';
        } catch (QueryException $e) {
            return (string) $e->getCode();
        }
    });

    expect($code)->toBe('22023');
});

it('moves no deadline: the case keeps its policy and clocks', function () {
    $before = DB::select('SELECT policy_version_id, started_at, original_due_at, due_at FROM cases.cases c
        JOIN sla.case_clocks k ON k.case_id = c.id AND k.policy_version_id = c.sla_policy_version_id WHERE c.id = ? ORDER BY k.kind', [$this->case]);
    $policy = DB::scalar('SELECT sla_policy_version_id FROM cases.cases WHERE id = ?', [$this->case]);

    ugSet($this->officer);

    expect($before)->not->toBe([])
        ->and(DB::scalar('SELECT sla_policy_version_id FROM cases.cases WHERE id = ?', [$this->case]))->toBe($policy)
        ->and($policy)->toBe(DB::scalar('SELECT sla.policy_version_for(NULL, false)'))
        ->and(DB::select('SELECT policy_version_id, started_at, original_due_at, due_at FROM cases.cases c
            JOIN sla.case_clocks k ON k.case_id = c.id AND k.policy_version_id = c.sla_policy_version_id WHERE c.id = ? ORDER BY k.kind', [$this->case]))
        ->toEqual($before);
});

it('sends a first-response breach on an urgent case to L3 at once', function () {
    $plain = $this->case('GMS-2019-001602', UG_OFFICE_A);
    ugMove($plain, 'assigned');
    ugMove($this->case, 'assigned');
    ugSet($this->officer);

    $later = now()->addDays(10)->toIso8601String();
    expect((int) DB::scalar('SELECT sla.escalate_at(?::uuid, ?::timestamptz)', [$plain, $later]))->toBe(1)
        ->and((int) DB::scalar('SELECT sla.escalate_at(?::uuid, ?::timestamptz)', [$this->case, $later]))->toBe(3)
        ->and(DB::scalar('SELECT reason FROM sla.escalation_events WHERE case_id = ?', [$this->case]))->toBe('urgent_breach');
});

it('never changes or deletes a change, even for the owner', function () {
    $change = ugSet($this->officer);

    expect(ugState("UPDATE cases.urgency_changes SET reason = 'Synthetic: another reason.' WHERE id = ?", [$change]))->toBe('55000')
        ->and(ugState('UPDATE cases.urgency_changes SET urgent = false WHERE id = ?', [$change]))->toBe('55000')
        ->and(ugState('UPDATE cases.urgency_changes SET case_id = ? WHERE id = ?', [$this->case('GMS-2019-001603', UG_OFFICE_A), $change]))->toBe('55000')
        ->and(ugState('UPDATE cases.urgency_changes SET changed_by = ? WHERE id = ?', [$this->supervisor->id, $change]))->toBe('55000')
        ->and(ugState("UPDATE cases.urgency_changes SET changed_role = 'supervisor' WHERE id = ?", [$change]))->toBe('55000')
        ->and(ugState('UPDATE cases.urgency_changes SET changed_at = now() WHERE id = ?', [$change]))->toBe('55000')
        ->and(ugState('UPDATE cases.urgency_changes SET id = gen_random_uuid() WHERE id = ?', [$change]))->toBe('55000')
        ->and(ugState('UPDATE cases.urgency_changes SET reason = NULL WHERE id = ?', [$change]))->toBe('55000')
        ->and(ugState('DELETE FROM cases.urgency_changes WHERE id = ?', [$change]))->toBe('55000');
});

it('keeps a reason whole in the table itself', function () {
    $insert = 'INSERT INTO cases.urgency_changes (case_id, urgent, reason, changed_by, changed_role) VALUES (?, true, ?, ?, ?)';

    expect(ugState($insert, [$this->case, ' 123456789 ', $this->officer->id, 'case_officer']))->toBe('23514')
        ->and(ugState($insert, [$this->case, str_repeat('a', 2001), $this->officer->id, 'case_officer']))->toBe('23514')
        ->and(ugState($insert, [$this->case, '1234567890', $this->officer->id, 'case_officer']))->toBe('');
});

it('clears the reasons when the case is tombstoned, and takes no more changes', function () {
    ugSet($this->officer);
    ugMove($this->case, 'closed');
    DB::update("UPDATE cases.cases SET filer_ref = NULL, description = NULL, description_language = NULL, incident_date = NULL,
        woreda_id = NULL, kebele_id = NULL, map_point = NULL, notice_tag = NULL, flags = '{}', tombstoned_at = now() WHERE id = ?", [$this->case]);

    expect(DB::select('SELECT urgent, reason, changed_role FROM cases.urgency_changes'))
        ->toEqual([(object) ['urgent' => true, 'reason' => null, 'changed_role' => 'case_officer']])
        ->and(fn () => ugClear($this->supervisor))->toThrow(CaseNotFound::class);
});

it('shows the changes only to staff who can see the case, and to no other role', function () {
    ugSet($this->officer);
    $elsewhere = ugStaff('Officer B2 Ug', 'case_officer', UG_OFFICE_B);
    $count = fn (StaffUser $user): int => test()->asRole('gms_staff', $user->id, fn () => (int) DB::scalar('SELECT count(*) FROM cases.urgency_changes'));

    expect($count($this->supervisor))->toBe(1)
        ->and($count($elsewhere))->toBe(0);

    foreach (['gms_citizen', 'gms_worker', 'gms_report', 'gms_audit'] as $role) {
        expect(ugState('SELECT * FROM cases.urgency_changes', role: $role))->toBe('42501')
            ->and(ugState('SELECT cases.set_urgent(?::uuid, true, ?, NULL)', [$this->case, UG_REASON], $role))->toBe('42501');
    }

    expect(ugState('INSERT INTO cases.urgency_changes (case_id, urgent, reason, changed_by, changed_role) VALUES (?, true, ?, ?, ?)',
        [$this->case, UG_REASON, $this->officer->id, 'case_officer'], 'gms_staff'))->toBe('42501')
        ->and(ugState('UPDATE cases.cases SET is_urgent = false', role: 'gms_staff'))->toBe('42501')
        ->and(DB::scalar("SELECT relforcerowsecurity FROM pg_class WHERE oid = 'cases.urgency_changes'::regclass"))->toBeTrue()
        ->and(array_map(fn (object $r): string => $r->grantee.':'.$r->privilege_type, DB::select(
            "SELECT grantee, privilege_type FROM information_schema.role_table_grants
             WHERE table_schema = 'cases' AND table_name = 'urgency_changes' AND grantee <> 'gms_owner' ORDER BY grantee, privilege_type"
        )))->toBe(['gms_staff:SELECT'])
        ->and(DB::scalar(
            "SELECT count(*) FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
             WHERE n.nspname = 'citizen' AND p.prosrc LIKE '%urgency_changes%'"
        ))->toBe(0);
});
