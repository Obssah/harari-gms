<?php

use App\Actions\Cases\CaseTasks;
use App\Models\StaffUser;
use Illuminate\Support\Facades\DB;

/*
| Who may be given a task on a case: cases.task_assignees (screen C05e;
| issue #494; Q128). Synthetic staff and cases only.
*/

/** A member of staff with $role, scoped to the office ('office', the default), the other office, the region or the independent queue. */
function ctaStaff(string $name, string $role, string $scope = 'office'): StaffUser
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
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, $office]);

    return StaffUser::query()->findOrFail($id);
}

/** @return array<string, string> id => name */
function ctaList(StaffUser $user, ?string $case = null): array
{
    return app(CaseTasks::class)->assignees($user, $case ?? test()->case);
}

/** The exception from $callback, as "Class: message"; '' when it passes. */
function ctaThrown(Closure $callback): string
{
    try {
        $callback();
    } catch (Throwable $e) {
        return class_basename($e).': '.$e->getMessage();
    }

    return '';
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Cta');
    $this->approver = $this->staff('Approver Cta');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CTA-A', 'Synthetic office A') RETURNING id");
    $this->otherOffice = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CTA-B', 'Synthetic office B') RETURNING id");
    $this->officer = ctaStaff('Officer Cta', 'case_officer');
    $this->case = $this->case('HR-2026-CTA01', $this->office);
});

it('is for staff only, and runs with the owner rights it needs', function () {
    foreach (['gms_staff', 'gms_worker', 'gms_citizen', 'gms_report', 'gms_audit', 'public'] as $role) {
        expect(DB::scalar("SELECT has_function_privilege(?, 'cases.task_assignees(uuid)', 'EXECUTE')", [$role]))->toBe($role === 'gms_staff', $role);
    }
    expect(DB::selectOne("SELECT prosecdef, provolatile FROM pg_proc WHERE oid = 'cases.task_assignees(uuid)'::regprocedure"))
        ->toEqual((object) ['prosecdef' => true, 'provolatile' => 'v']);
});

it('lists by name exactly the colleagues a task may be given, and leaves the caller as they were', function () {
    $supervisor = ctaStaff('Bekele Supervisor Cta', 'supervisor');
    $head = ctaStaff('Abebe Head Cta', 'office_head');
    $appellate = ctaStaff('Chaltu Appellate Cta', 'appellate_officer', 'region');
    $queue = ctaStaff('Dawit Queue Cta', 'independent_queue_handler');
    $triage = ctaStaff('Triage Cta', 'triage_officer', 'region');
    $elsewhere = ctaStaff('Elsewhere Cta', 'case_officer', 'other');
    $disabled = ctaStaff('Disabled Cta', 'case_officer');
    DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = now() WHERE id = ?", [$disabled->id]);
    $ended = ctaStaff('Ended Cta', 'case_officer');
    DB::update("UPDATE access.role_assignments SET valid_to = now() - interval '1 day', valid_from = now() - interval '2 days' WHERE staff_user_id = ?", [$ended->id]);
    $later = ctaStaff('Later Cta', 'case_officer');
    DB::update("UPDATE access.role_assignments SET valid_from = now() + interval '1 day' WHERE staff_user_id = ?", [$later->id]);
    $excluded = ctaStaff('Excluded Cta', 'case_officer');
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $excluded->id]);

    $expected = [$head->id => 'Abebe Head Cta', $supervisor->id => 'Bekele Supervisor Cta', $appellate->id => 'Chaltu Appellate Cta',
        $queue->id => 'Dawit Queue Cta', $this->officer->id => 'Officer Cta'];
    expect(ctaList($this->officer))->toBe($expected)
        ->and(array_keys(ctaList($this->officer)))->toBe(array_keys($expected))
        ->and(ctaList($supervisor))->toBe($expected);

    // The caller's own identity is back in place after the list, though
    // the caller is not the last one asked.
    expect($this->asRole('gms_staff', $supervisor->id, function () {
        expect(DB::select('SELECT * FROM cases.task_assignees(?::uuid)', [$this->case]))->toHaveCount(5);

        return DB::scalar("SELECT current_setting('app.staff_id', true)");
    }))->toBe($supervisor->id);

    // Every one listed is taken by cases.add_case_task, and no one else is.
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'investigation', state_changed_at = now() WHERE id = ?", [$this->case]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    $tasks = app(CaseTasks::class);
    $day = (string) DB::scalar('SELECT (sla.local_day(now()) + 1)::text');
    foreach (array_keys($expected) as $id) {
        expect($tasks->add($this->officer, $this->case, 'task', 'Ask the kebele for the land register', $id, $day))->toBeString();
    }
    foreach ([$triage, $elsewhere, $disabled, $ended, $later, $excluded] as $who) {
        expect(ctaThrown(fn () => $tasks->add($this->officer, $this->case, 'task', 'Ask the kebele for the land register', $who->id, $day)))
            ->toBe('InvalidArgumentException: A task is for active staff who handle cases and can see the case.', $who->name);
    }
});

it('lists only the independent queue on a senior-official case', function () {
    $queue = ctaStaff('Queue Cta', 'independent_queue_handler', 'independent_queue');
    ctaStaff('Regional Cta', 'case_officer', 'region');
    $senior = $this->case('HR-2026-CTA02', $this->office, 'senior_official');

    expect(ctaList($queue, $senior))->toBe([$queue->id => 'Queue Cta']);
});

it('refuses a case the caller cannot see, and a caller who does not handle cases', function () {
    $triage = ctaStaff('Triage Cta', 'triage_officer');
    $elsewhere = ctaStaff('Elsewhere Cta', 'case_officer', 'other');
    $tombstoned = $this->case('HR-2026-CTA03', $this->office);
    DB::update('UPDATE cases.cases SET tombstoned_at = now() WHERE id = ?', [$tombstoned]);

    expect(ctaThrown(fn () => ctaList($elsewhere)))->toBe('CaseNotFound: No such case.')
        ->and(ctaThrown(fn () => ctaList($this->officer, $tombstoned)))->toBe('CaseNotFound: No such case.')
        ->and(ctaThrown(fn () => ctaList($this->officer, '00000000-0000-7000-8000-00000000dead')))->toBe('CaseNotFound: No such case.')
        ->and(ctaThrown(fn () => ctaList($this->officer, 'not-a-uuid')))->toBe('CaseNotFound: No such case.')
        ->and(ctaThrown(fn () => ctaList($triage)))->toBe('CaseTaskRefused: Only the staff who handle cases add tasks.');
});
