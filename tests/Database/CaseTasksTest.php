<?php

use App\Actions\Cases\CaseTasks;
use App\Domain\Cases\CaseNotFound;
use App\Models\StaffUser;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Tasks, hearings and field visits on a case (screen C05e; issue #335;
| Q128). Synthetic staff and cases only.
*/

/** A member of staff with $role, scoped to the office ('office', the default), the other office, or the region. */
function ctkStaff(string $name, string $role, string $scope = 'office'): StaffUser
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

/** Moves the case to $state, as the state machine would. */
function ctkMove(string $case, string $state): void
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update(
        'UPDATE cases.cases SET state = ?, state_changed_at = now(), closure_reason = ?, closed_at = ? WHERE id = ?',
        [$state, $state === 'closed' ? 'resolved' : null, $state === 'closed' ? now() : null, $case],
    );
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
}

/** The Addis Ababa day $days from today, Y-m-d. */
function ctkDay(int $days = 0): string
{
    return (string) DB::scalar('SELECT (sla.local_day(now()) + ?::integer)::text', [$days]);
}

/** @param  array<string, mixed>  $args */
function ctkAdd(StaffUser $user, StaffUser|string $assignee, array $args = []): string
{
    $args += ['case' => test()->case, 'kind' => 'task', 'title' => 'Ask the kebele for the land register', 'due' => ctkDay(3), 'starts' => null, 'place' => null];

    return app(CaseTasks::class)->add(
        $user, $args['case'], $args['kind'], $args['title'], $assignee instanceof StaffUser ? $assignee->id : $assignee,
        $args['due'], $args['starts'], $args['place'], '192.0.2.140',
    );
}

/** @return list<array<string, mixed>> */
function ctkList(StaffUser $user, ?string $case = null): array
{
    return test()->asRole('gms_staff', $user->id, fn () => app(CaseTasks::class)->forCase($user, $case ?? test()->case));
}

/** @return list<array<string, mixed>> */
function ctkMine(StaffUser $user): array
{
    return test()->asRole('gms_staff', $user->id, fn () => app(CaseTasks::class)->mine($user));
}

/** The SQLSTATE of a statement, run in its own savepoint; '' when it passes. */
function ctkState(string $sql, array $bindings = []): string
{
    DB::beginTransaction();
    try {
        DB::statement($sql, $bindings);
        DB::rollBack();

        return '';
    } catch (QueryException $e) {
        DB::rollBack();

        return (string) $e->getCode();
    }
}

/** The exception's message from $callback, as "Class: message"; '' when it passes. */
function ctkThrown(Closure $callback): string
{
    try {
        $callback();
    } catch (Throwable $e) {
        return class_basename($e).': '.$e->getMessage();
    }

    return '';
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Ctk');
    $this->approver = $this->staff('Approver Ctk');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CTK-A', 'Synthetic office A') RETURNING id");
    $this->otherOffice = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CTK-B', 'Synthetic office B') RETURNING id");
    $this->officer = ctkStaff('Officer Ctk', 'case_officer');
    $this->colleague = ctkStaff('Colleague Ctk', 'case_officer');
    $this->supervisor = ctkStaff('Supervisor Ctk', 'supervisor');
    $this->head = ctkStaff('Head Ctk', 'office_head');
    $this->case = $this->case('HR-2026-CTK01', $this->office);
    ctkMove($this->case, 'investigation');
});

it('reaches the table only through the functions and the case-visible policy', function () {
    $can = fn (string $role, string $function): bool => (bool) DB::scalar("SELECT has_function_privilege(?, ?, 'EXECUTE')", [$role, $function]);
    $staff = ['cases.add_case_task(uuid, text, text, uuid, date, timestamptz, text, inet)',
        'cases.complete_case_task(uuid, text, inet)', 'cases.cancel_case_task(uuid, text, inet)'];

    foreach (['gms_staff', 'gms_worker', 'gms_citizen', 'gms_report', 'gms_audit', 'public'] as $role) {
        foreach ($staff as $function) {
            expect($can($role, $function))->toBe($role === 'gms_staff', "{$role} {$function}");
        }
        foreach (['cases.open_task_for_update(uuid)', 'cases.tasks_tombstoned()', 'cases.guard_task()'] as $function) {
            expect($can($role, $function))->toBeFalse("{$role} {$function}");
        }
        expect(DB::scalar("SELECT has_table_privilege(?, 'cases.tasks', 'SELECT')", [$role]))->toBe($role === 'gms_staff', $role)
            ->and(DB::scalar("SELECT has_table_privilege(?, 'cases.tasks', 'INSERT, UPDATE, DELETE, TRUNCATE')", [$role]))->toBeFalse($role);
    }
    expect(DB::scalar("SELECT relrowsecurity AND relforcerowsecurity FROM pg_class WHERE oid = 'cases.tasks'::regclass"))->toBeTrue();
});

it('adds a task for a colleague who sees the case, and audits it without text', function () {
    $id = ctkAdd($this->officer, $this->colleague, ['title' => "  Ask the kebele for the land register\n"]);

    expect(DB::selectOne('SELECT case_id, kind, title, assignee_staff_id, due_on::text AS due_on, starts_at, place, status, outcome,
                                 created_by, created_role, closed_by, closed_role, closed_at FROM cases.tasks WHERE id = ?', [$id]))
        ->toEqual((object) ['case_id' => $this->case, 'kind' => 'task', 'title' => 'Ask the kebele for the land register',
            'assignee_staff_id' => $this->colleague->id, 'due_on' => ctkDay(3), 'starts_at' => null, 'place' => null, 'status' => 'open',
            'outcome' => null, 'created_by' => $this->officer->id, 'created_role' => 'case_officer', 'closed_by' => null,
            'closed_role' => null, 'closed_at' => null])
        ->and(DB::select("SELECT actor_ref, actor_role, case_id, subject, data, host(source_ip) AS ip FROM audit.events WHERE action = 'task.added'"))
        ->toEqual([(object) ['actor_ref' => $this->officer->id, 'actor_role' => 'case_officer', 'case_id' => $this->case,
            'subject' => 'cases.tasks:'.$id, 'data' => '{"kind": "task", "due_on": "'.ctkDay(3).'", "assignee": "'.$this->colleague->id.'"}',
            'ip' => '192.0.2.140']]);

    // A task for oneself, due today.
    $own = ctkAdd($this->officer, $this->officer, ['due' => ctkDay()]);
    expect(DB::scalar('SELECT due_on::text FROM cases.tasks WHERE id = ?', [$own]))->toBe(ctkDay());
});

it('schedules a hearing on the Addis Ababa day it starts, and a field visit at a place', function () {
    DB::statement("SET TIME ZONE 'UTC'");
    $day = ctkDay(5);
    $late = "{$day} 21:30:00+00"; // already the next day in Addis Ababa

    $hearing = ctkAdd($this->supervisor, $this->officer, ['kind' => 'hearing', 'title' => 'Hear both sides', 'due' => null,
        'starts' => "{$day} 09:30:00+03", 'place' => ' Woreda hall, room 2 ']);
    $late = ctkAdd($this->supervisor, $this->officer, ['kind' => 'hearing', 'title' => 'Hear both sides', 'due' => ctkDay(6),
        'starts' => $late, 'place' => 'Woreda hall']);
    $visit = ctkAdd($this->officer, $this->officer, ['kind' => 'field_visit', 'title' => 'See the fence', 'place' => 'Kebele 04, plot 17']);

    expect(DB::selectOne('SELECT due_on::text AS due_on, place FROM cases.tasks WHERE id = ?', [$hearing]))
        ->toEqual((object) ['due_on' => $day, 'place' => 'Woreda hall, room 2'])
        ->and(DB::scalar('SELECT due_on::text FROM cases.tasks WHERE id = ?', [$late]))->toBe(ctkDay(6))
        ->and(DB::scalar('SELECT place FROM cases.tasks WHERE id = ?', [$visit]))->toBe('Kebele 04, plot 17');
});

dataset('ctk invalid', [
    'unknown kind' => [['kind' => 'meeting'], 'a task is a task'],
    'short title' => [['title' => ' ab '], 'title of 3 to 200'],
    'long title' => [['title' => str_repeat('a', 201)], 'title of 3 to 200'],
    'short place' => [['place' => 'ab'], 'place has 3 to 200'],
    'long place' => [['kind' => 'field_visit', 'place' => str_repeat('a', 201)], 'place has 3 to 200'],
    'hearing without a start' => [['kind' => 'hearing', 'place' => 'Woreda hall'], 'a start time and a place'],
    'hearing without a place' => [['kind' => 'hearing', 'due' => null, 'starts' => 'tomorrow 09:00+03'], 'a start time and a place'],
    'hearing on another day' => [['kind' => 'hearing', 'due' => 'day+1', 'starts' => 'day+2 09:00+03', 'place' => 'Woreda hall'], 'due on the day it starts'],
    'hearing in the past' => [['kind' => 'hearing', 'due' => null, 'starts' => 'day-1 09:00+03', 'place' => 'Woreda hall'], 'due today or later'],
    'start time on a task' => [['starts' => 'day+3 09:00+03'], 'only a hearing has a start time'],
    'start time on a visit' => [['kind' => 'field_visit', 'starts' => 'day+3 09:00+03', 'place' => 'Plot 17'], 'only a hearing has a start time'],
    'field visit without a place' => [['kind' => 'field_visit'], 'a field visit has a place'],
    'due yesterday' => [['due' => 'day-1'], 'due today or later'],
    'no due day' => [['due' => null], 'due today or later'],
]);

it('refuses a task that does not fit', function (array $args, string $message) {
    foreach (['due', 'starts'] as $key) {
        if (isset($args[$key])) {
            $args[$key] = preg_replace_callback('/^(day([+-]\d+)|tomorrow)/', fn (array $m): string => ctkDay((int) ($m[2] ?? 1)), $args[$key]);
        }
    }

    DB::beginTransaction();
    try {
        DB::select("SELECT set_config('app.staff_id', ?, true)", [$this->officer->id]);
        DB::select('SELECT cases.add_case_task(?::uuid, ?, ?, ?::uuid, ?::date, ?::timestamptz, ?, NULL)', [
            $this->case, $args['kind'] ?? 'task', $args['title'] ?? 'Ask the kebele', $this->colleague->id,
            array_key_exists('due', $args) ? $args['due'] : ctkDay(3), $args['starts'] ?? null, $args['place'] ?? null,
        ]);
        $code = '';
    } catch (QueryException $e) {
        $code = $e->getCode().' '.($e->errorInfo[2] ?? '');
    } finally {
        DB::rollBack();
    }

    expect($code)->toStartWith('22023')->toContain($message)
        ->and(fn () => ctkAdd($this->officer, $this->colleague, $args))->toThrow(InvalidArgumentException::class);
})->with('ctk invalid');

it('gives a task only to active staff who handle cases and see it', function () {
    $triage = ctkStaff('Triage Ctk', 'triage_officer', 'region');
    $elsewhere = ctkStaff('Elsewhere Ctk', 'case_officer', 'other');
    $disabled = ctkStaff('Disabled Ctk', 'case_officer');
    DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = now() WHERE id = ?", [$disabled->id]);
    $ended = ctkStaff('Ended Ctk', 'case_officer');
    DB::update("UPDATE access.role_assignments SET valid_to = now() - interval '1 day', valid_from = now() - interval '2 days' WHERE staff_user_id = ?", [$ended->id]);
    $appellate = ctkStaff('Appellate Ctk', 'appellate_officer');
    $queue = ctkStaff('Queue Ctk', 'independent_queue_handler');

    foreach ([$triage, $elsewhere, $disabled, $ended, 'not-a-uuid', '00000000-0000-7000-8000-00000000dead'] as $who) {
        expect(ctkThrown(fn () => ctkAdd($this->officer, $who)))
            ->toBe('InvalidArgumentException: A task is for active staff who handle cases and can see the case.');
    }
    foreach ([$this->head, $this->supervisor, $appellate, $queue] as $who) {
        expect(ctkAdd($this->officer, $who))->toBeString();
    }
    expect(DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'task.added'"))->toBe(4);
});

it('lets only staff who handle cases and see it add a task, while it is being worked on', function () {
    $triage = ctkStaff('Triage Ctk', 'triage_officer', 'region');
    $elsewhere = ctkStaff('Elsewhere Ctk', 'supervisor', 'other');

    expect(ctkThrown(fn () => ctkAdd($triage, $this->officer)))->toBe('CaseTaskRefused: Only the staff who handle cases add tasks.')
        ->and(ctkThrown(fn () => ctkAdd($elsewhere, $this->officer)))->toBe('CaseNotFound: No such case.')
        ->and(ctkThrown(fn () => ctkAdd($this->officer, $this->colleague, ['case' => '00000000-0000-7000-8000-00000000dead'])))->toBe('CaseNotFound: No such case.')
        ->and(ctkThrown(fn () => ctkAdd($this->officer, $this->colleague, ['case' => 'HR-2026-CTK01'])))->toBe('CaseNotFound: No such case.');

    foreach (['registered', 'triage', 'resolved', 'closed'] as $state) {
        ctkMove($this->case, $state);
        expect(ctkThrown(fn () => ctkAdd($this->officer, $this->colleague)))->toBe('CaseTaskRefused: Tasks are added while the case is being worked on.', $state);
    }
    foreach (['assigned', 'investigation', 'awaiting_citizen', 'on_hold', 'pending_approval', 'appeal'] as $state) {
        ctkMove($this->case, $state);
        expect(ctkAdd($this->officer, $this->colleague))->toBeString();
    }

    ctkMove($this->case, 'closed');
    DB::update('UPDATE cases.cases SET tombstoned_at = now() WHERE id = ?', [$this->case]);
    expect(ctkThrown(fn () => ctkAdd($this->officer, $this->colleague)))->toBe('CaseNotFound: No such case.');
});

it('lets the assignee, a supervisor or an office head complete a task, once', function () {
    $task = ctkAdd($this->officer, $this->colleague);
    $other = ctkAdd($this->officer, $this->colleague);
    $third = ctkAdd($this->colleague, $this->officer);
    $hearing = ctkAdd($this->officer, $this->colleague, ['kind' => 'hearing', 'due' => null, 'starts' => ctkDay(2).' 10:00+03', 'place' => 'Woreda hall']);
    $visit = ctkAdd($this->officer, $this->colleague, ['kind' => 'field_visit', 'place' => 'Plot 17']);

    expect(ctkThrown(fn () => app(CaseTasks::class)->complete($this->officer, $task)))
        ->toBe('CaseTaskRefused: The assignee, a supervisor or an office head completes a task.');

    app(CaseTasks::class)->complete($this->colleague, $task, null, '192.0.2.141');
    expect(DB::selectOne('SELECT status, outcome, closed_by, closed_role, closed_at IS NOT NULL AS closed FROM cases.tasks WHERE id = ?', [$task]))
        ->toEqual((object) ['status' => 'done', 'outcome' => null, 'closed_by' => $this->colleague->id, 'closed_role' => 'case_officer', 'closed' => true])
        ->and(DB::selectOne("SELECT actor_ref, actor_role, case_id, subject, data, host(source_ip) AS ip FROM audit.events WHERE action = 'task.done'"))
        ->toEqual((object) ['actor_ref' => $this->colleague->id, 'actor_role' => 'case_officer', 'case_id' => $this->case,
            'subject' => 'cases.tasks:'.$task, 'data' => '{"kind": "task"}', 'ip' => '192.0.2.141'])
        ->and(ctkThrown(fn () => app(CaseTasks::class)->complete($this->colleague, $task)))->toBe('CaseTaskRefused: The task is already done or cancelled.');

    app(CaseTasks::class)->complete($this->supervisor, $other, '  Register received. ');
    app(CaseTasks::class)->complete($this->head, $third);
    expect(DB::selectOne('SELECT outcome, closed_role FROM cases.tasks WHERE id = ?', [$other]))
        ->toEqual((object) ['outcome' => 'Register received.', 'closed_role' => 'supervisor'])
        ->and(DB::scalar('SELECT closed_role FROM cases.tasks WHERE id = ?', [$third]))->toBe('office_head');

    foreach ([$hearing, $visit] as $id) {
        expect(ctkThrown(fn () => app(CaseTasks::class)->complete($this->colleague, $id)))
            ->toBe('InvalidArgumentException: A hearing or a field visit says what came of it, in 3 to 2000 characters.')
            ->and(ctkThrown(fn () => app(CaseTasks::class)->complete($this->colleague, $id, 'ok')))
            ->toBe('InvalidArgumentException: A hearing or a field visit says what came of it, in 3 to 2000 characters.')
            ->and(ctkThrown(fn () => app(CaseTasks::class)->complete($this->colleague, $id, str_repeat('a', 2001))))
            ->toBe('InvalidArgumentException: A hearing or a field visit says what came of it, in 3 to 2000 characters.');
        app(CaseTasks::class)->complete($this->colleague, $id, 'Both sides agreed on the boundary.');
    }
    expect(DB::scalar("SELECT count(*) FROM cases.tasks WHERE status = 'done' AND outcome = 'Both sides agreed on the boundary.'"))->toBe(2);
});

it('lets whoever added a task, a supervisor or an office head cancel it, with a reason', function () {
    $task = ctkAdd($this->officer, $this->colleague);
    $other = ctkAdd($this->officer, $this->colleague);
    $third = ctkAdd($this->colleague, $this->officer);

    expect(ctkThrown(fn () => app(CaseTasks::class)->cancel($this->colleague, $task, 'Not needed now.')))
        ->toBe('CaseTaskRefused: Whoever added the task, a supervisor or an office head cancels it.')
        ->and(ctkThrown(fn () => app(CaseTasks::class)->cancel($this->officer, $task, 'no')))
        ->toBe('InvalidArgumentException: A cancelled task gives a reason of 3 to 2000 characters.');

    app(CaseTasks::class)->cancel($this->officer, $task, ' The register was found in the file. ', '192.0.2.142');
    app(CaseTasks::class)->cancel($this->supervisor, $other, 'Moved to next week.');
    app(CaseTasks::class)->cancel($this->head, $third, 'Moved to next week.');

    expect(DB::selectOne('SELECT status, outcome, closed_by, closed_role FROM cases.tasks WHERE id = ?', [$task]))
        ->toEqual((object) ['status' => 'cancelled', 'outcome' => 'The register was found in the file.', 'closed_by' => $this->officer->id, 'closed_role' => 'case_officer'])
        ->and(DB::scalar('SELECT closed_role FROM cases.tasks WHERE id = ?', [$other]))->toBe('supervisor')
        ->and(DB::scalar('SELECT closed_role FROM cases.tasks WHERE id = ?', [$third]))->toBe('office_head')
        ->and(DB::selectOne("SELECT actor_ref, subject, data, host(source_ip) AS ip FROM audit.events WHERE action = 'task.cancelled' ORDER BY id LIMIT 1"))
        ->toEqual((object) ['actor_ref' => $this->officer->id, 'subject' => 'cases.tasks:'.$task, 'data' => '{"kind": "task"}', 'ip' => '192.0.2.142'])
        ->and(ctkThrown(fn () => app(CaseTasks::class)->cancel($this->officer, $task, 'Again, please.')))->toBe('CaseTaskRefused: The task is already done or cancelled.')
        ->and(ctkThrown(fn () => app(CaseTasks::class)->complete($this->colleague, $other)))->toBe('CaseTaskRefused: The task is already done or cancelled.');
});

it('hides a task on a case the person cannot see, or with no such id', function () {
    $task = ctkAdd($this->officer, $this->colleague);
    $elsewhere = ctkStaff('Elsewhere Ctk', 'supervisor', 'other');

    foreach (['not-a-uuid', '00000000-0000-7000-8000-00000000dead', $task] as $id) {
        expect(ctkThrown(fn () => app(CaseTasks::class)->complete($elsewhere, $id, 'Done here.')))->toBe('CaseTaskNotFound: No task has that id.')
            ->and(ctkThrown(fn () => app(CaseTasks::class)->cancel($elsewhere, $id, 'Done here.')))->toBe('CaseTaskNotFound: No task has that id.');
    }

    ctkMove($this->case, 'closed');
    DB::update('UPDATE cases.cases SET tombstoned_at = now() WHERE id = ?', [$this->case]);
    expect(ctkThrown(fn () => app(CaseTasks::class)->complete($this->colleague, $task)))->toBe('CaseTaskNotFound: No task has that id.');
});

it('keeps the table’s own rules on a row written without the functions', function () {
    $visit = ctkAdd($this->officer, $this->colleague, ['kind' => 'field_visit', 'place' => 'Plot 17']);
    $copy = fn (string $kind, string $title, string $place, string $status, string $outcome, string $closed): string => ctkState(
        "INSERT INTO cases.tasks (case_id, kind, title, assignee_staff_id, due_on, place, status, outcome, created_by, created_role, closed_by, closed_role, closed_at)
         SELECT case_id, {$kind}, {$title}, assignee_staff_id, due_on, {$place}, {$status}, {$outcome}, created_by, created_role, {$closed} FROM cases.tasks WHERE id = ?",
        [$visit],
    );
    $open = 'NULL, NULL, NULL';
    $done = "created_by, 'case_officer', now()";

    expect($copy('kind', 'title', 'place', "'open'", 'NULL', $open))->toBe('')
        ->and($copy("'call'", 'title', 'place', "'open'", 'NULL', $open))->toBe('23514')
        ->and($copy('kind', "'ab'", 'place', "'open'", 'NULL', $open))->toBe('23514')
        ->and($copy('kind', 'repeat(\'a\', 201)', 'place', "'open'", 'NULL', $open))->toBe('23514')
        ->and($copy('kind', 'repeat(\'a\', 200)', 'place', "'open'", 'NULL', $open))->toBe('')
        ->and($copy('kind', 'title', "'ab'", "'open'", 'NULL', $open))->toBe('23514')
        ->and($copy('kind', 'title', 'place', "'closed'", "'Went there'", $done))->toBe('23514')
        ->and($copy('kind', 'title', 'place', "'open'", "'Went there'", $open))->toBe('23514')
        ->and($copy('kind', 'title', 'place', "'done'", "'ab'", $done))->toBe('23514')
        ->and($copy('kind', 'title', 'place', "'done'", "'Went there'", $done))->toBe('')
        ->and($copy('kind', 'title', 'place', "'done'", "'Went there'", $open))->toBe('23514')
        ->and($copy('kind', 'title', 'place', "'done'", "'Went there'", 'created_by, NULL, now()'))->toBe('23514')
        ->and($copy('kind', 'title', 'place', "'done'", "'Went there'", "created_by, 'case_officer', NULL"))->toBe('23514');
});

it('never deletes a task or changes it, except to close it once and to clear its texts at the tombstone', function () {
    $task = ctkAdd($this->officer, $this->colleague, ['kind' => 'field_visit', 'place' => 'Plot 17']);
    $hearing = ctkAdd($this->officer, $this->colleague, ['kind' => 'hearing', 'due' => null, 'starts' => ctkDay(2).' 10:00+03', 'place' => 'Woreda hall']);

    foreach ([
        'UPDATE cases.tasks SET due_on = due_on + 1 WHERE id = ?',
        'UPDATE cases.tasks SET assignee_staff_id = created_by WHERE id = ?',
        "UPDATE cases.tasks SET title = 'Another title' WHERE id = ?",
        "UPDATE cases.tasks SET place = 'Another place' WHERE id = ?",
        "UPDATE cases.tasks SET kind = 'task' WHERE id = ?",
        'UPDATE cases.tasks SET created_at = now() WHERE id = ?',
        "UPDATE cases.tasks SET created_role = 'supervisor' WHERE id = ?",
        'UPDATE cases.tasks SET case_id = case_id WHERE id = ?',
        'DELETE FROM cases.tasks WHERE id = ?',
    ] as $sql) {
        expect(ctkState($sql, [$task]))->toBe(in_array($sql, ['UPDATE cases.tasks SET case_id = case_id WHERE id = ?'], true) ? '' : '55000', $sql);
    }
    expect(ctkState("UPDATE cases.tasks SET starts_at = starts_at + interval '1 hour' WHERE id = ?", [$hearing]))->toBe('55000')
        ->and(ctkState("UPDATE cases.tasks SET starts_at = starts_at + interval '1 day' WHERE id = ?", [$hearing]))->toBe('55000')
        ->and(ctkState('INSERT INTO cases.tasks (case_id, kind, title, assignee_staff_id, due_on, starts_at, place, created_by, created_role)
                        SELECT case_id, kind, title, assignee_staff_id, due_on + 1, starts_at, place, created_by, created_role FROM cases.tasks WHERE id = ?', [$hearing]))->toBe('23514')
        ->and(ctkState("INSERT INTO cases.tasks (case_id, kind, title, assignee_staff_id, due_on, starts_at, place, created_by, created_role)
                        SELECT case_id, 'task', title, assignee_staff_id, due_on, starts_at, place, created_by, created_role FROM cases.tasks WHERE id = ?", [$hearing]))->toBe('23514')
        ->and(ctkState('INSERT INTO cases.tasks (case_id, kind, title, assignee_staff_id, due_on, starts_at, place, created_by, created_role)
                        SELECT case_id, kind, title, assignee_staff_id, due_on, starts_at, place, created_by, created_role FROM cases.tasks WHERE id = ?', [$hearing]))->toBe('')
        ->and(ctkState("UPDATE cases.tasks SET outcome = 'Too early' WHERE id = ?", [$task]))->toBe('55000')
        ->and(ctkState("UPDATE cases.tasks SET status = 'done' WHERE id = ?", [$task]))->toBe('23514')
        ->and(ctkState('TRUNCATE cases.tasks'))->toBe('42501');

    app(CaseTasks::class)->complete($this->colleague, $task, 'The fence stands on the line.');
    foreach ([
        "UPDATE cases.tasks SET status = 'open', outcome = NULL, closed_by = NULL, closed_role = NULL, closed_at = NULL WHERE id = ?",
        "UPDATE cases.tasks SET status = 'cancelled' WHERE id = ?",
        "UPDATE cases.tasks SET outcome = 'Changed later' WHERE id = ?",
        'UPDATE cases.tasks SET closed_at = now() WHERE id = ?',
        'UPDATE cases.tasks SET closed_by = created_by WHERE id = ?',
        "UPDATE cases.tasks SET closed_role = 'office_head' WHERE id = ?",
        'UPDATE cases.tasks SET title = NULL WHERE id = ?',
    ] as $sql) {
        expect(ctkState($sql, [$task]))->toBe('55000', $sql);
    }

    ctkMove($this->case, 'closed');
    DB::update('UPDATE cases.cases SET tombstoned_at = now() WHERE id = ?', [$this->case]);
    expect(DB::select('SELECT title, place, outcome, status FROM cases.tasks WHERE case_id = ? ORDER BY created_at, id', [$this->case]))
        ->toEqual([(object) ['title' => null, 'place' => null, 'outcome' => null, 'status' => 'done'],
            (object) ['title' => null, 'place' => null, 'outcome' => null, 'status' => 'open']])
        ->and(ctkState("UPDATE cases.tasks SET title = 'Back again' WHERE id = ?", [$task]))->toBe('55000');
});

it('lists a case’s tasks, open ones soonest first (a timed hearing before the day’s other tasks), and each person’s own open tasks', function () {
    $later = ctkAdd($this->officer, $this->colleague, ['due' => ctkDay(9), 'title' => 'Later task']);
    $soon = ctkAdd($this->officer, $this->colleague, ['due' => ctkDay(2), 'title' => 'Soon task']);
    $hearing = ctkAdd($this->officer, $this->colleague, ['kind' => 'hearing', 'title' => 'Hearing', 'due' => null, 'starts' => ctkDay(2).' 14:00+03', 'place' => 'Woreda hall']);
    $today = ctkAdd($this->officer, $this->colleague, ['due' => ctkDay(), 'title' => 'Today task']);
    $done = ctkAdd($this->officer, $this->officer, ['title' => 'Done task']);
    $cancelled = ctkAdd($this->officer, $this->colleague, ['title' => 'Cancelled task']);
    app(CaseTasks::class)->complete($this->officer, $done);
    app(CaseTasks::class)->cancel($this->officer, $cancelled, 'Not needed now.');
    $overdue = ctkAdd($this->officer, $this->colleague, ['title' => 'Overdue task']);
    // Past the guard: the cancellation a minute after the completion, and a task already late.
    DB::statement('SET LOCAL session_replication_role = replica');
    DB::update("UPDATE cases.tasks SET closed_at = closed_at + interval '1 minute' WHERE id = ?", [$cancelled]);
    DB::update('UPDATE cases.tasks SET due_on = due_on - 5 WHERE id IN (?, ?)', [$overdue, $done]);
    DB::statement('SET LOCAL session_replication_role = origin');

    $other = $this->case('HR-2026-CTK02', $this->otherOffice);
    ctkMove($other, 'investigation');
    $elsewhere = ctkStaff('Elsewhere Ctk', 'case_officer', 'other');
    ctkAdd($elsewhere, $elsewhere, ['case' => $other, 'title' => 'Other office task']);

    $list = ctkList($this->supervisor);
    expect(array_column($list, 'title'))->toBe(['Overdue task', 'Today task', 'Hearing', 'Soon task', 'Later task', 'Cancelled task', 'Done task'])
        ->and(array_column($list, 'overdue'))->toBe([true, false, false, false, false, false, false])
        ->and($list[2])->toMatchArray(['id' => $hearing, 'kind' => 'hearing', 'assignee_id' => $this->colleague->id,
            'assignee_name' => 'Colleague Ctk', 'due_on' => ctkDay(2), 'place' => 'Woreda hall', 'status' => 'open', 'created_by' => $this->officer->id])
        ->and($list[5])->toMatchArray(['status' => 'cancelled', 'outcome' => 'Not needed now.', 'closed_by' => $this->officer->id])
        ->and(DB::scalar('SELECT ?::timestamptz = ?::timestamptz', [$list[2]['starts_at'], ctkDay(2).' 14:00+03']))->toBeTrue()
        ->and(array_column(ctkMine($this->colleague), 'title'))->toBe(['Overdue task', 'Today task', 'Hearing', 'Soon task', 'Later task'])
        ->and(array_column(ctkMine($this->colleague), 'overdue'))->toBe([true, false, false, false, false])
        ->and(ctkMine($this->colleague)[0])->toMatchArray(['case_id' => $this->case, 'reference' => 'HR-2026-CTK01', 'overdue' => true])
        ->and(ctkMine($this->officer))->toBe([])
        ->and(array_column(ctkMine($elsewhere), 'title'))->toBe(['Other office task'])
        ->and(fn () => ctkList($elsewhere))->toThrow(CaseNotFound::class)
        ->and(fn () => ctkList($this->officer, 'not-a-uuid'))->toThrow(CaseNotFound::class)
        ->and(test()->asRole('gms_staff', $elsewhere->id, fn () => DB::scalar('SELECT count(*) FROM cases.tasks')))->toBe(1);

    expect([$later, $soon, $today])->each->toBeString();
});

it('says in plain words what was wrong with a task', function (array $args, string $message) {
    $args = array_map(fn (mixed $v): mixed => is_string($v) ? str_replace(['{yesterday}', '{in2}'], [ctkDay(-1), ctkDay(2)], $v) : $v, $args);

    expect(ctkThrown(fn () => ctkAdd($this->officer, $this->colleague, $args)))->toBe("InvalidArgumentException: {$message}");
})->with([
    'kind' => [['kind' => 'call'], 'A task is a task, a hearing or a field visit, with a valid date.'],
    'title' => [['title' => 'ab'], 'A task has a title of 3 to 200 characters.'],
    'due' => [['due' => '{yesterday}'], 'A task is due today or later; a hearing is due on the day it starts.'],
    'start time' => [['starts' => '{in2} 10:00+03'], 'A hearing has a start time and a place; a field visit has a place; places have 3 to 200 characters.'],
    'place' => [['kind' => 'field_visit'], 'A hearing has a start time and a place; a field visit has a place; places have 3 to 200 characters.'],
]);

it('takes today from Addis Ababa, whatever the session’s time zone', function () {
    $zone = (string) DB::scalar("SELECT current_setting('TimeZone')");
    try {
        // Twelve hours behind UTC, the local day can still be yesterday in Addis Ababa: yesterday stays refused.
        DB::statement("SET LOCAL TIME ZONE 'Etc/GMT+12'");
        $late = ctkThrown(fn () => ctkAdd($this->officer, $this->colleague, ['due' => ctkDay(-1)]));
        // Fourteen hours ahead, the local day can already be tomorrow: today stays allowed.
        DB::statement("SET LOCAL TIME ZONE 'Etc/GMT-14'");
        $today = ctkThrown(fn () => ctkAdd($this->officer, $this->colleague, ['due' => ctkDay()]));
    } finally {
        DB::statement('SELECT set_config(?, ?, true)', ['TimeZone', $zone]);
    }

    expect($late)->toBe('InvalidArgumentException: A task is due today or later; a hearing is due on the day it starts.')
        ->and($today)->toBe('');
});

it('leaves the caller as the staff member once it has checked the assignee', function () {
    DB::select("SELECT set_config('app.staff_id', ?, true)", [$this->officer->id]);
    DB::select('SELECT cases.add_case_task(?::uuid, ?, ?, ?::uuid, ?::date, NULL, NULL, NULL)', [$this->case, 'task', 'Ask the kebele', $this->colleague->id, ctkDay(1)]);

    expect(DB::scalar("SELECT current_setting('app.staff_id')"))->toBe($this->officer->id);
});
