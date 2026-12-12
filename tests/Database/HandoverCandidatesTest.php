<?php

use App\Actions\Cases\HandOverCase;
use App\Actions\Cases\ListHandoverCandidates;
use App\Models\StaffUser;
use Illuminate\Support\Facades\DB;

/*
| Who a case can be handed to: cases.handover_candidates (screen C05;
| issue #512; Q84). Synthetic staff and cases only.
*/

/** A member of staff with $role, scoped to the office ('office', the default), the other office, the region or the independent queue. */
function hcdStaff(string $name, string $role, string $scope = 'office'): StaffUser
{
    $id = test()->staff($name);
    $office = match ($scope) {
        'office' => test()->office,
        'other' => test()->otherOffice,
        default => null,
    };
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $role, $office === null ? $scope : 'office', $office, test()->granter, test()->approver],
    );
    if ($scope !== 'independent_queue') {
        DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, $office]);
    }

    return StaffUser::query()->findOrFail($id);
}

/** Route a case to its office and have $officer accept it (T3, T5), as the state machine would. */
function hcdAccept(string $case, StaffUser $officer): void
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'assigned', state_changed_at = now() WHERE id = ?", [$case]);
    DB::select("SELECT set_config('app.staff_id', ?, true)", [$officer->id]);
    DB::update("UPDATE cases.cases SET state = 'investigation', state_changed_at = now() WHERE id = ?", [$case]);
    DB::select("SELECT set_config('app.staff_id', '', true)");
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
}

/** @return array<string, string> id => name */
function hcdList(StaffUser $user, ?string $case = null): array
{
    return app(ListHandoverCandidates::class)->handle($user, $case ?? test()->case);
}

/** The exception from $callback, as "Class: message"; '' when it passes. */
function hcdThrown(Closure $callback): string
{
    try {
        $callback();
    } catch (Throwable $e) {
        return class_basename($e).': '.$e->getMessage();
    }

    return '';
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Hcd');
    $this->approver = $this->staff('Approver Hcd');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-HCD-A', 'Synthetic office A') RETURNING id");
    $this->otherOffice = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-HCD-B', 'Synthetic office B') RETURNING id");
    $this->officer = hcdStaff('Officer Hcd', 'case_officer');
    $this->supervisor = hcdStaff('Supervisor Hcd', 'supervisor');
    $this->case = $this->case('HR-2026-HCD01', $this->office);
    hcdAccept($this->case, $this->officer);
});

it('is for staff only, and runs with the owner rights it needs', function () {
    foreach (['gms_staff', 'gms_worker', 'gms_citizen', 'gms_report', 'gms_audit', 'public'] as $role) {
        expect(DB::scalar("SELECT has_function_privilege(?, 'cases.handover_candidates(uuid)', 'EXECUTE')", [$role]))->toBe($role === 'gms_staff', $role);
    }
    expect(DB::selectOne("SELECT prosecdef, provolatile FROM pg_proc WHERE oid = 'cases.handover_candidates(uuid)'::regprocedure"))
        ->toEqual((object) ['prosecdef' => true, 'provolatile' => 'v']);
});

it('lists by name exactly the officers the case may be handed to, and leaves the caller as they were', function () {
    $colleague = hcdStaff('Colleague Hcd', 'case_officer');
    $regional = hcdStaff('Abebe Regional Hcd', 'case_officer', 'region');
    $queue = hcdStaff('Bontu Queue Hcd', 'independent_queue_handler', 'region');
    $triage = hcdStaff('Triage Hcd', 'triage_officer', 'region');
    $head = hcdStaff('Head Hcd', 'office_head');
    $elsewhere = hcdStaff('Elsewhere Hcd', 'case_officer', 'other');
    $disabled = hcdStaff('Disabled Hcd', 'case_officer');
    DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = now() WHERE id = ?", [$disabled->id]);
    $ended = hcdStaff('Ended Hcd', 'case_officer');
    DB::update("UPDATE access.role_assignments SET valid_to = now() - interval '1 day', valid_from = now() - interval '2 days' WHERE staff_user_id = ?", [$ended->id]);
    $later = hcdStaff('Later Hcd', 'case_officer');
    DB::update("UPDATE access.role_assignments SET valid_from = now() + interval '1 day' WHERE staff_user_id = ?", [$later->id]);
    $excluded = hcdStaff('Excluded Hcd', 'case_officer');
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $excluded->id]);

    $expected = [$regional->id => 'Abebe Regional Hcd', $queue->id => 'Bontu Queue Hcd', $colleague->id => 'Colleague Hcd'];
    expect(hcdList($this->supervisor))->toBe($expected)
        ->and(array_keys(hcdList($this->supervisor)))->toBe(array_keys($expected));

    // The caller's own identity is back in place after the list, though
    // the caller is not the last one asked.
    expect($this->asRole('gms_staff', $this->supervisor->id, function () {
        expect(DB::select('SELECT * FROM cases.handover_candidates(?::uuid)', [$this->case]))->toHaveCount(3);

        return DB::scalar("SELECT current_setting('app.staff_id', true)");
    }))->toBe($this->supervisor->id);

    // Every one listed is taken by cases.hand_over_case, and no one else is.
    $handOver = fn (StaffUser $to): string => app(HandOverCase::class)->handle($this->supervisor, $this->case, $to->id, 'The officer is on leave.');
    foreach ([$triage, $head, $elsewhere, $disabled, $ended, $later, $excluded, $this->supervisor] as $who) {
        expect(hcdThrown(fn () => $handOver($who)))->toBe('InvalidArgumentException: hand_over_case is missing a value it needs.', $who->name);
    }
    foreach ([$regional, $queue, $colleague] as $who) {
        expect($handOver($who))->toBeString();
    }

    // The officer who now has it is no longer listed, and the first one is again.
    expect(hcdList($this->supervisor))->toBe([$regional->id => 'Abebe Regional Hcd', $queue->id => 'Bontu Queue Hcd', $this->officer->id => 'Officer Hcd']);
});

it('lists only the independent queue on a senior-official case, for the queue', function () {
    $queue = hcdStaff('Queue Hcd', 'independent_queue_handler', 'independent_queue');
    $queue2 = hcdStaff('Queue Two Hcd', 'independent_queue_handler', 'independent_queue');
    hcdStaff('Regional Hcd', 'case_officer', 'region');
    $senior = $this->case('HR-2026-HCD02', $this->office, 'senior_official');
    hcdAccept($senior, $queue);

    expect(hcdList($queue2, $senior))->toBe([$queue2->id => 'Queue Two Hcd'])
        ->and(hcdList($queue, $senior))->toBe([$queue2->id => 'Queue Two Hcd'])
        ->and(hcdThrown(fn () => hcdList($this->supervisor, $senior)))->toBe('CaseNotFound: No such case.');
});

it('refuses a case the caller cannot see, a caller who does not hand cases over, and a case no officer has', function () {
    $head = hcdStaff('Head Hcd', 'office_head');
    $elsewhere = hcdStaff('Elsewhere Hcd', 'supervisor', 'other');
    $tombstoned = $this->case('HR-2026-HCD03', $this->office);
    hcdAccept($tombstoned, $this->officer);
    DB::update('UPDATE cases.cases SET tombstoned_at = now() WHERE id = ?', [$tombstoned]);
    $registered = $this->case('HR-2026-HCD04', $this->office);
    $routed = $this->case('HR-2026-HCD05', $this->office);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'assigned', state_changed_at = now() WHERE id = ?", [$routed]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");

    expect(hcdThrown(fn () => hcdList($elsewhere)))->toBe('CaseNotFound: No such case.')
        ->and(hcdThrown(fn () => hcdList($this->supervisor, $tombstoned)))->toBe('CaseNotFound: No such case.')
        ->and(hcdThrown(fn () => hcdList($this->supervisor, '00000000-0000-7000-8000-00000000dead')))->toBe('CaseNotFound: No such case.')
        ->and(hcdThrown(fn () => hcdList($this->supervisor, 'not-a-uuid')))->toBe('CaseNotFound: No such case.')
        ->and(hcdThrown(fn () => hcdList($this->officer)))->toBe('TransitionRefused: hand_over_case is not allowed on this case.')
        ->and(hcdThrown(fn () => hcdList($head)))->toBe('TransitionRefused: hand_over_case is not allowed on this case.')
        ->and(hcdThrown(fn () => hcdList($this->supervisor, $registered)))->toBe('TransitionNotAllowed: hand_over_case is not allowed now.')
        ->and(hcdThrown(fn () => hcdList($this->supervisor, $routed)))->toBe('TransitionNotAllowed: hand_over_case is not allowed now.');
});
