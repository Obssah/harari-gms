<?php

use App\Actions\Cases\ListSensitivityChanges;
use App\Actions\Cases\SetSensitivity;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Models\StaffUser;
use App\Support\Auth\StepUpRequired;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| A case's sensitivity (issue #222; domain-model.md §3 rule 5; Q79).
| Synthetic staff, cases and texts only. The case's lead office is A.
*/

const SNS_OFFICE_A = '00000000-0000-7000-8000-0000000009a1';
const SNS_OFFICE_B = '00000000-0000-7000-8000-0000000009b1';
const SNS_REASON = 'Synthetic: the filer names a harassment complaint.';

/**
 * A staff member with one role, scoped to one office, to the region
 * (null) or to the independent queue ('queue').
 */
function snsStaff(string $name, string $role, ?string $office = null): StaffUser
{
    $id = test()->staff($name);
    $queue = $office === 'queue';
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $role, $queue ? 'independent_queue' : ($office === null ? 'region' : 'office'), $queue ? null : $office, test()->granter, test()->approver],
    );
    if (! $queue) {
        DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, $office]);
    }

    return StaffUser::query()->findOrFail($id);
}

function snsSet(StaffUser $user, string $sensitivity, ?string $case = null, string $reason = SNS_REASON): string
{
    return (new SetSensitivity)->handle($user, $case ?? test()->case, $sensitivity, $reason, '192.0.2.40');
}

function snsStepUp(StaffUser $user, ?string $case = null): void
{
    StaffContext::run($user->id, fn () => DB::select("SELECT access.record_step_up('case.sensitivity_lower', ?::uuid)", [$case ?? test()->case]));
}

/** Set a case's sensitivity directly, as a seed. */
function snsSeed(string $sensitivity, ?string $case = null): void
{
    DB::update('UPDATE cases.cases SET sensitivity = ? WHERE id = ?', [$sensitivity, $case ?? test()->case]);
}

/** The list as a person reads it, under the staff RLS policies. */
function snsList(StaffUser $user, ?string $case = null): array
{
    return test()->asRole('gms_staff', $user->id, fn () => (new ListSensitivityChanges)->handle($user, $case ?? test()->case));
}

function snsNow(?string $case = null): string
{
    return (string) DB::scalar('SELECT sensitivity FROM cases.cases WHERE id = ?', [$case ?? test()->case]);
}

/** Move a case to a state, as the state machine would. */
function snsMove(string $case, string $state): void
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update(
        'UPDATE cases.cases SET state = ?, state_changed_at = now(), closure_reason = ?, closed_at = ? WHERE id = ?',
        [$state, $state === 'closed' ? 'resolved' : null, $state === 'closed' ? now() : null, $case],
    );
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
}

/** The SQLSTATE of a statement, run in its own savepoint; '' when it passes. */
function snsState(string $sql, array $bindings = [], ?string $role = null): string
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
    $this->granter = $this->staff('Granter Sns');
    $this->approver = $this->staff('Approver Sns');
    foreach ([SNS_OFFICE_A => 'OFF-SNS-A', SNS_OFFICE_B => 'OFF-SNS-B'] as $id => $code) {
        DB::insert("INSERT INTO directory.offices (id, code, name) VALUES (?, ?, 'Synthetic office')", [$id, $code]);
    }
    $this->case = $this->case('GMS-2019-001701', SNS_OFFICE_A);
    snsMove($this->case, 'triage');
    $this->triage = snsStaff('Triage Sns', 'triage_officer');
    $this->supervisor = snsStaff('Supervisor Sns', 'supervisor', SNS_OFFICE_A);
});

it('raises a case with its reason, lowers it with a supervisor and a step-up, and audits both with the levels only', function () {
    $raised = snsSet($this->triage, 'sensitive', reason: "  \n".SNS_REASON."\n ");
    expect(snsNow())->toBe('sensitive');

    expect(fn () => snsSet($this->supervisor, 'normal', reason: 'Synthetic: not sensitive after all.'))->toThrow(StepUpRequired::class)
        ->and(snsNow())->toBe('sensitive');

    snsStepUp($this->supervisor);
    $lowered = snsSet($this->supervisor, 'normal', reason: 'Synthetic: not sensitive after all.');

    expect(snsNow())->toBe('normal')
        ->and(array_map(fn (object $r): array => (array) $r, DB::select(
            'SELECT id, from_sensitivity, to_sensitivity, reason, changed_by, changed_role FROM cases.sensitivity_changes ORDER BY changed_at, id'
        )))->toBe([
            ['id' => $raised, 'from_sensitivity' => 'normal', 'to_sensitivity' => 'sensitive', 'reason' => SNS_REASON,
                'changed_by' => $this->triage->id, 'changed_role' => 'triage_officer'],
            ['id' => $lowered, 'from_sensitivity' => 'sensitive', 'to_sensitivity' => 'normal', 'reason' => 'Synthetic: not sensitive after all.',
                'changed_by' => $this->supervisor->id, 'changed_role' => 'supervisor'],
        ])
        ->and(DB::scalar('SELECT count(*) FROM access.step_up_grants WHERE used_at IS NOT NULL'))->toBe(1);

    $events = DB::select(
        "SELECT action, actor_kind, actor_ref, actor_role, case_id, subject, data, source_ip::text AS ip FROM audit.events
         WHERE action = 'case.sensitivity_changed' ORDER BY id"
    );
    expect(array_map(fn (object $e): array => (array) $e, $events))->toBe([
        ['action' => 'case.sensitivity_changed', 'actor_kind' => 'staff', 'actor_ref' => $this->triage->id, 'actor_role' => 'triage_officer',
            'case_id' => $this->case, 'subject' => 'cases.sensitivity_changes:'.$raised, 'data' => '{"to": "sensitive", "from": "normal"}', 'ip' => '192.0.2.40/32'],
        ['action' => 'case.sensitivity_changed', 'actor_kind' => 'staff', 'actor_ref' => $this->supervisor->id, 'actor_role' => 'supervisor',
            'case_id' => $this->case, 'subject' => 'cases.sensitivity_changes:'.$lowered, 'data' => '{"to": "normal", "from": "sensitive"}', 'ip' => '192.0.2.40/32'],
    ]);
});

it('lets triage, the officer and their seniors raise a case, with no step-up', function () {
    $translator = snsStaff('Translator Sns', 'translator');
    expect(fn () => snsSet($translator, 'sensitive'))->toThrow(TransitionRefused::class)
        ->and(snsNow())->toBe('normal');

    foreach (['triage_officer', 'case_officer', 'independent_queue_handler', 'supervisor', 'office_head', 'grievance_office_head'] as $role) {
        $change = snsSet(snsStaff("Raiser {$role}", $role), 'sea_sh');
        expect(DB::scalar('SELECT changed_role FROM cases.sensitivity_changes WHERE id = ?', [$change]))->toBe($role)
            ->and(snsNow())->toBe('sea_sh');
        snsSeed('normal');
    }

    // sensitive is below sea_sh and senior_official: raising it needs no supervisor either.
    snsSeed('sensitive');
    $officer = snsStaff('Officer Sns', 'case_officer', SNS_OFFICE_A);
    snsSet($officer, 'sea_sh');
    expect(snsNow())->toBe('sea_sh')
        ->and(DB::scalar('SELECT count(*) FROM access.step_up_grants'))->toBe(0);
});

it('lowers a case, or moves it sideways, only with a supervisor or above', function (string $from, string $to) {
    snsSeed($from);
    $officer = snsStaff('Officer Sns', 'case_officer', SNS_OFFICE_A);

    foreach ([$this->triage, $officer] as $person) {
        snsStepUp($person);
        expect(fn () => snsSet($person, $to))->toThrow(TransitionRefused::class);
    }
    expect(snsNow())->toBe($from)
        ->and(DB::scalar('SELECT count(*) FROM access.step_up_grants WHERE used_at IS NOT NULL'))->toBe(0);

    foreach (['supervisor', 'office_head', 'grievance_office_head'] as $role) {
        $person = snsStaff("Lowerer {$role}", $role);
        snsStepUp($person);
        $change = snsSet($person, $to);
        expect(DB::scalar('SELECT changed_role FROM cases.sensitivity_changes WHERE id = ?', [$change]))->toBe($role)
            ->and(snsNow())->toBe($to);
        snsSeed($from);
    }
})->with([
    'sensitive to normal' => ['sensitive', 'normal'],
    'sea_sh to sensitive' => ['sea_sh', 'sensitive'],
    'sea_sh to normal' => ['sea_sh', 'normal'],
    'sea_sh to senior_official' => ['sea_sh', 'senior_official'],
]);

it('records the most specific role of a person who holds two', function () {
    $both = snsStaff('Triage And Officer Sns', 'triage_officer');
    $senior = snsStaff('Supervisor And Head Sns', 'office_head');
    foreach ([[$both, 'case_officer'], [$senior, 'supervisor']] as [$person, $role]) {
        DB::insert(
            "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, 'region', NULL, ?, ?)",
            [$person->id, $role, test()->granter, test()->approver],
        );
    }
    $role = fn (string $change): string => (string) DB::scalar('SELECT changed_role FROM cases.sensitivity_changes WHERE id = ?', [$change]);

    expect($role(snsSet($both, 'sensitive')))->toBe('triage_officer');
    snsStepUp($senior);
    expect($role(snsSet($senior, 'normal')))->toBe('supervisor')
        ->and($role(snsSet($senior, 'sea_sh')))->toBe('supervisor');
});

it('spends only a step-up for this case and action', function () {
    snsSeed('sensitive');
    $other = $this->case('GMS-2019-001702', SNS_OFFICE_A);
    snsStepUp($this->supervisor, $other);
    StaffContext::run($this->supervisor->id, fn () => DB::select("SELECT access.record_step_up('conflict.clear', ?::uuid)", [$this->case]));

    expect(fn () => snsSet($this->supervisor, 'normal'))->toThrow(StepUpRequired::class)
        ->and(snsNow())->toBe('sensitive')
        ->and(DB::scalar('SELECT count(*) FROM access.step_up_grants WHERE used_at IS NOT NULL'))->toBe(0);
});

it('sends a senior-official case to the independent queue, where only its supervisor lowers it', function () {
    $officer = snsStaff('Officer Sns', 'case_officer', SNS_OFFICE_A);
    $handler = snsStaff('Handler Sns', 'independent_queue_handler', 'queue');
    $queueSupervisor = snsStaff('Queue Supervisor Sns', 'supervisor', 'queue');
    $sees = fn (StaffUser $user): int => test()->asRole('gms_staff', $user->id,
        fn () => (int) DB::scalar('SELECT count(*) FROM cases.cases WHERE id = ?', [$this->case]));

    expect($sees($handler))->toBe(0);
    snsSet($officer, 'senior_official');

    expect($sees($officer))->toBe(0)
        ->and($sees($this->supervisor))->toBe(0)
        ->and($sees($handler))->toBe(1)
        ->and($sees($queueSupervisor))->toBe(1);

    // The office's own supervisor no longer sees it, so cannot bring it back.
    snsStepUp($this->supervisor);
    expect(fn () => snsSet($this->supervisor, 'normal'))->toThrow(CaseNotFound::class);

    snsStepUp($handler);
    expect(fn () => snsSet($handler, 'sea_sh'))->toThrow(TransitionRefused::class);

    snsStepUp($queueSupervisor);
    snsSet($queueSupervisor, 'sensitive');
    expect(snsNow())->toBe('sensitive')
        ->and($sees($this->supervisor))->toBe(1)
        ->and($sees($handler))->toBe(0);
});

it('works only on a case the person can see', function () {
    $elsewhere = snsStaff('Officer B Sns', 'case_officer', SNS_OFFICE_B);
    $excluded = snsStaff('Supervisor Excluded Sns', 'supervisor');
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $excluded->id]);

    expect(fn () => snsSet($elsewhere, 'sensitive'))->toThrow(CaseNotFound::class)
        ->and(fn () => snsSet($excluded, 'sensitive'))->toThrow(CaseNotFound::class)
        ->and(fn () => snsSet($elsewhere, 'sensitive', '00000000-0000-7000-8000-000000000000'))->toThrow(CaseNotFound::class)
        ->and(snsNow())->toBe('normal');
});

it('changes a case in any state, closed included', function (string $state) {
    snsMove($this->case, $state);

    snsSet($this->triage, 'sensitive');
    snsStepUp($this->supervisor);
    snsSet($this->supervisor, 'normal');
    expect(DB::scalar('SELECT count(*) FROM cases.sensitivity_changes'))->toBe(2);
})->with(['registered', 'assigned', 'investigation', 'on_hold', 'resolved', 'closed']);

it('refuses the level the case already has, an unknown level, and a missing one', function () {
    expect(fn () => snsSet($this->triage, 'normal'))->toThrow(TransitionNotAllowed::class)
        ->and(fn () => snsSet($this->triage, 'secret'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => snsSet($this->triage, 'Sensitive'))->toThrow(InvalidArgumentException::class);

    $code = test()->asRole('gms_staff', $this->triage->id, function () {
        try {
            DB::select('SELECT cases.set_sensitivity(?::uuid, NULL, ?, NULL)', [$this->case, SNS_REASON]);

            return '';
        } catch (QueryException $e) {
            return (string) $e->getCode();
        }
    });

    // The same level is refused as such, even to someone who could not change it, and before any step-up is spent.
    snsSeed('sea_sh');
    snsStepUp($this->supervisor);
    expect($code)->toBe('22023')
        ->and(fn () => snsSet(snsStaff('Translator Sns', 'translator'), 'sea_sh'))->toThrow(TransitionNotAllowed::class)
        ->and(fn () => snsSet($this->supervisor, 'sea_sh'))->toThrow(TransitionNotAllowed::class)
        ->and(DB::scalar('SELECT count(*) FROM access.step_up_grants WHERE used_at IS NOT NULL'))->toBe(0)
        ->and(DB::scalar('SELECT count(*) FROM cases.sensitivity_changes'))->toBe(0);
});

it('needs a reason of 10 to 2000 characters, checked before the step-up is spent', function (string $reason) {
    expect(fn () => snsSet($this->triage, 'sensitive', reason: $reason))->toThrow(InvalidArgumentException::class)
        ->and(snsNow())->toBe('normal');

    snsSeed('sensitive');
    snsStepUp($this->supervisor);
    expect(fn () => snsSet($this->supervisor, 'normal', reason: $reason))->toThrow(InvalidArgumentException::class)
        ->and(snsNow())->toBe('sensitive')
        ->and(DB::scalar('SELECT count(*) FROM access.step_up_grants WHERE used_at IS NOT NULL'))->toBe(0)
        ->and(DB::scalar('SELECT count(*) FROM cases.sensitivity_changes'))->toBe(0);
})->with([
    'blank' => [" \t\n"],
    'nine characters' => ["  123456789\n"],
    'too long' => [str_repeat('a', 2001)],
]);

it('takes a reason of exactly 10 or 2000 characters', function () {
    snsSet($this->triage, 'sensitive', reason: '  1234567890 ');
    snsSet($this->triage, 'sea_sh', reason: str_repeat('ሀ', 2000));

    expect(DB::select('SELECT char_length(reason) AS n FROM cases.sensitivity_changes ORDER BY changed_at, id'))
        ->toEqual([(object) ['n' => 10], (object) ['n' => 2000]]);
});

it('lists a case\'s changes oldest first, to those who see the case', function () {
    $first = snsSet($this->triage, 'sensitive');
    $second = snsSet($this->triage, 'sea_sh', reason: 'Synthetic: the filer adds a harassment detail.');
    $elsewhere = snsStaff('Officer B2 Sns', 'case_officer', SNS_OFFICE_B);

    $list = snsList($this->supervisor);
    expect(array_map(fn (array $r): array => [$r['id'], $r['from'], $r['to'], $r['reason'], $r['changed_by'], $r['changed_by_name'], $r['changed_role']], $list))->toBe([
        [$first, 'normal', 'sensitive', SNS_REASON, $this->triage->id, 'Triage Sns', 'triage_officer'],
        [$second, 'sensitive', 'sea_sh', 'Synthetic: the filer adds a harassment detail.', $this->triage->id, 'Triage Sns', 'triage_officer'],
    ])
        ->and($list[0]['changed_at'])->toBeString()
        ->and(snsList($elsewhere))->toBe([]);
});

it('never changes or deletes a change, even for the owner', function () {
    $change = snsSet($this->triage, 'sensitive');

    expect(snsState("UPDATE cases.sensitivity_changes SET reason = 'Synthetic: another reason.' WHERE id = ?", [$change]))->toBe('55000')
        ->and(snsState("UPDATE cases.sensitivity_changes SET from_sensitivity = 'sea_sh' WHERE id = ?", [$change]))->toBe('55000')
        ->and(snsState("UPDATE cases.sensitivity_changes SET to_sensitivity = 'sea_sh' WHERE id = ?", [$change]))->toBe('55000')
        ->and(snsState('UPDATE cases.sensitivity_changes SET case_id = ? WHERE id = ?', [$this->case('GMS-2019-001703', SNS_OFFICE_A), $change]))->toBe('55000')
        ->and(snsState('UPDATE cases.sensitivity_changes SET changed_by = ? WHERE id = ?', [$this->supervisor->id, $change]))->toBe('55000')
        ->and(snsState("UPDATE cases.sensitivity_changes SET changed_role = 'supervisor' WHERE id = ?", [$change]))->toBe('55000')
        ->and(snsState('UPDATE cases.sensitivity_changes SET changed_at = now() WHERE id = ?', [$change]))->toBe('55000')
        ->and(snsState('UPDATE cases.sensitivity_changes SET id = gen_random_uuid() WHERE id = ?', [$change]))->toBe('55000')
        ->and(snsState('UPDATE cases.sensitivity_changes SET reason = NULL WHERE id = ?', [$change]))->toBe('55000')
        ->and(snsState('DELETE FROM cases.sensitivity_changes WHERE id = ?', [$change]))->toBe('55000');
});

it('keeps each row whole in the table itself', function () {
    $insert = 'INSERT INTO cases.sensitivity_changes (case_id, from_sensitivity, to_sensitivity, reason, changed_by, changed_role) VALUES (?, ?, ?, ?, ?, ?)';
    $row = fn (string $from, string $to, string $reason): array => [$this->case, $from, $to, $reason, $this->triage->id, 'triage_officer'];

    expect(snsState($insert, $row('normal', 'sensitive', ' 123456789 ')))->toBe('23514')
        ->and(snsState($insert, $row('normal', 'sensitive', str_repeat('a', 2001))))->toBe('23514')
        ->and(snsState($insert, $row('sensitive', 'sensitive', SNS_REASON)))->toBe('23514')
        ->and(snsState($insert, $row('normal', 'secret', SNS_REASON)))->toBe('23514')
        ->and(snsState($insert, $row('secret', 'normal', SNS_REASON)))->toBe('23514')
        ->and(snsState($insert, $row('normal', 'sensitive', '1234567890')))->toBe('');
});

it('clears the reasons when the case is tombstoned, and takes no more changes', function () {
    snsSet($this->triage, 'sensitive');
    snsMove($this->case, 'closed');
    DB::update("UPDATE cases.cases SET filer_ref = NULL, description = NULL, description_language = NULL, incident_date = NULL,
        woreda_id = NULL, kebele_id = NULL, map_point = NULL, notice_tag = NULL, flags = '{}', tombstoned_at = now() WHERE id = ?", [$this->case]);

    expect(DB::select('SELECT from_sensitivity, to_sensitivity, reason FROM cases.sensitivity_changes'))
        ->toEqual([(object) ['from_sensitivity' => 'normal', 'to_sensitivity' => 'sensitive', 'reason' => null]])
        ->and(fn () => snsSet($this->triage, 'sea_sh'))->toThrow(CaseNotFound::class)
        ->and(snsNow())->toBe('sensitive');
});

it('shows the changes only to staff who can see the case, and to no other role', function () {
    snsSet($this->triage, 'sensitive');
    $elsewhere = snsStaff('Officer B3 Sns', 'case_officer', SNS_OFFICE_B);
    $count = fn (StaffUser $user): int => test()->asRole('gms_staff', $user->id, fn () => (int) DB::scalar('SELECT count(*) FROM cases.sensitivity_changes'));

    expect($count($this->supervisor))->toBe(1)
        ->and($count($elsewhere))->toBe(0);

    foreach (['gms_citizen', 'gms_worker', 'gms_report', 'gms_audit'] as $role) {
        expect(snsState('SELECT * FROM cases.sensitivity_changes', role: $role))->toBe('42501')
            ->and(snsState("SELECT cases.set_sensitivity(?::uuid, 'sea_sh', ?, NULL)", [$this->case, SNS_REASON], $role))->toBe('42501');
    }

    expect(snsState("INSERT INTO cases.sensitivity_changes (case_id, from_sensitivity, to_sensitivity, reason, changed_by, changed_role) VALUES (?, 'normal', 'sea_sh', ?, ?, 'triage_officer')",
        [$this->case, SNS_REASON, $this->triage->id], 'gms_staff'))->toBe('42501')
        ->and(snsState("UPDATE cases.cases SET sensitivity = 'normal'", role: 'gms_staff'))->toBe('42501')
        ->and(snsState("SELECT cases.sensitivity_rank('normal')", role: 'gms_staff'))->toBe('42501')
        ->and(DB::scalar("SELECT relforcerowsecurity FROM pg_class WHERE oid = 'cases.sensitivity_changes'::regclass"))->toBeTrue()
        ->and(array_map(fn (object $r): string => $r->grantee.':'.$r->privilege_type, DB::select(
            "SELECT grantee, privilege_type FROM information_schema.role_table_grants
             WHERE table_schema = 'cases' AND table_name = 'sensitivity_changes' AND grantee <> 'gms_owner' ORDER BY grantee, privilege_type"
        )))->toBe(['gms_staff:SELECT'])
        ->and(DB::scalar(
            "SELECT count(*) FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
             WHERE n.nspname = 'citizen' AND p.prosrc LIKE '%sensitivity_changes%'"
        ))->toBe(0);
});
