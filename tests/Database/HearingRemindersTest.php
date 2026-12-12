<?php

use App\Actions\Messaging\SendHearingReminders;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| The citizen is reminded of a hearing the day before (issue #352; Q136).
| Synthetic cases and staff only; the hearings are written straight into
| cases.tasks as the owner, and every test is rolled back.
*/

const HRM_OFFICE = '00000000-0000-7000-8000-0000000005a1';

/**
 * A hearing on $case that starts $startsIn from now and was set $setAgo
 * ago (SQL intervals); a task or field visit when $kind says so; $id
 * fixes the task's id.
 */
function hrmHearing(string $startsIn, string $setAgo = '3 days', string $kind = 'hearing', ?string $case = null, ?string $id = null): string
{
    return (string) DB::scalar(
        "WITH s AS (SELECT clock_timestamp() + ?::interval AS at)
         INSERT INTO cases.tasks (id, case_id, kind, title, assignee_staff_id, due_on, starts_at, place, created_by, created_role, created_at)
         SELECT coalesce(?::uuid, uuidv7()), ?, ?, 'Hearing with the kebele land officer', ?, (s.at AT TIME ZONE 'Africa/Addis_Ababa')::date,
                CASE WHEN ? = 'hearing' THEN s.at END, 'Woreda 03 office, room 4', ?, 'case_officer', clock_timestamp() - ?::interval
         FROM s RETURNING id",
        [$startsIn, $id, $case ?? test()->case, $kind, test()->officer, $kind, test()->officer, $setAgo],
    );
}

/** The reminder run as gms_worker: the count sent, or "SQLSTATE x". */
function hrmRemind(string $role = 'gms_worker'): mixed
{
    DB::beginTransaction();
    try {
        DB::statement('SET LOCAL ROLE '.$role);
        $sent = DB::scalar('SELECT messaging.send_hearing_reminders()');
        DB::statement('RESET ROLE');
        DB::commit();

        return $sent;
    } catch (QueryException $e) {
        DB::rollBack();

        return 'SQLSTATE '.$e->getCode();
    }
}

function hrmChannel(?string $case = null): void
{
    DB::insert("INSERT INTO messaging.notice_preferences (case_id, channels) VALUES (?, '{push}')", [$case ?? test()->case]);
}

/** The case's notice events on push, as "status:event,event", oldest first. */
function hrmNotices(?string $case = null): array
{
    return array_map(
        fn (object $r): string => $r->status.':'.$r->events,
        DB::select(
            "SELECT status, array_to_string(events, ',') AS events FROM messaging.notification_outbox WHERE case_id = ? AND channel = 'push' ORDER BY created_at, id",
            [$case ?? test()->case],
        ),
    );
}

function hrmReminded(string $task): bool
{
    return (bool) DB::scalar('SELECT citizen_reminded_at IS NOT NULL FROM cases.tasks WHERE id = ?', [$task]);
}

beforeEach(function () {
    $this->officer = $this->staff('Officer Hrm');
    $this->case = $this->case('HR-2026-HRM01', HRM_OFFICE);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'investigation', notice_tag = 'HR36', locale = 'om' WHERE id = ?", [$this->case]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
});

it('reminds the citizen of a hearing within the next 24 hours, once, and audits it', function () {
    $hearing = hrmHearing('20 hours');
    hrmChannel();

    expect(hrmRemind())->toBe(1)
        ->and(hrmReminded($hearing))->toBeTrue()
        ->and(hrmNotices())->toBe(['queued:hearing_reminder'])
        ->and(DB::scalar("SELECT action || ' ' || subject || ' ' || actor_kind FROM audit.events WHERE case_id = ? AND action = 'hearing.reminded'", [test()->case]))
        ->toBe("hearing.reminded cases.tasks:{$hearing} system")
        ->and(hrmRemind())->toBe(0)
        ->and(hrmNotices())->toBe(['queued:hearing_reminder']);
});

it('waits until the hearing is a day away, and lets a past one be', function (string $startsIn, int $expected) {
    $hearing = hrmHearing($startsIn, '5 days');

    expect(hrmRemind())->toBe($expected)
        ->and(hrmReminded($hearing))->toBe($expected === 1);
})->with([
    'in 25 hours' => ['25 hours', 0],
    'in 24 hours less a minute' => ['23 hours 59 minutes', 1],
    'in a minute' => ['1 minute', 1],
    'an hour ago' => ['-1 hour', 0],
]);

it('sends none for a hearing set less than a day ahead, which had its own notice', function () {
    $hearing = hrmHearing('20 hours', '2 hours');

    expect(hrmRemind())->toBe(0)
        ->and(hrmReminded($hearing))->toBeFalse();
});

it('sends none for a hearing done or cancelled, a task or a field visit', function () {
    $done = hrmHearing('20 hours');
    $cancelled = hrmHearing('21 hours');
    DB::update(
        "UPDATE cases.tasks SET status = CASE WHEN id = ? THEN 'done' ELSE 'cancelled' END, closed_by = ?, closed_role = 'case_officer', closed_at = clock_timestamp() WHERE id IN (?, ?)",
        [$done, test()->officer, $done, $cancelled],
    );
    $task = hrmHearing('20 hours', kind: 'task');
    $visit = hrmHearing('20 hours', kind: 'field_visit');

    expect(hrmRemind())->toBe(0)
        ->and(array_map(hrmReminded(...), [$done, $cancelled, $task, $visit]))->toBe([false, false, false, false]);
});

it('sends none on a closed case', function () {
    $hearing = hrmHearing('20 hours');
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'closed', closure_reason = 'resolved', closed_at = now() WHERE id = ?", [test()->case]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");

    expect(hrmRemind())->toBe(0)
        ->and(hrmReminded($hearing))->toBeFalse();
});

it('marks the hearing of a case with no channel, which sends nothing', function () {
    $hearing = hrmHearing('20 hours');

    expect(hrmRemind())->toBe(1)
        ->and(hrmReminded($hearing))->toBeTrue()
        ->and(hrmNotices())->toBe([]);
});

it('reminds each hearing on its own case, soonest first', function () {
    $other = $this->case('HR-2026-HRM02', HRM_OFFICE);
    // Neither id order is the start order.
    $middle = hrmHearing('10 hours', id: '00000000-0000-7000-8000-00000000a001');
    $sooner = hrmHearing('2 hours', case: $other, id: '00000000-0000-7000-8000-00000000a002');
    $later = hrmHearing('22 hours', id: '00000000-0000-7000-8000-00000000a003');
    hrmChannel($other);

    expect(hrmRemind())->toBe(3)
        ->and(hrmNotices($other))->toBe(['queued:hearing_reminder'])
        ->and(array_column(DB::select(
            "SELECT subject FROM audit.events WHERE action = 'hearing.reminded' ORDER BY id",
        ), 'subject'))->toBe(["cases.tasks:{$sooner}", "cases.tasks:{$middle}", "cases.tasks:{$later}"]);
});

it('keeps the reminder mark to hearings', function () {
    $task = hrmHearing('20 hours', kind: 'task');

    expect(fn () => DB::update('UPDATE cases.tasks SET citizen_reminded_at = now() WHERE id = ?', [$task]))
        ->toThrow(QueryException::class, 'tasks_reminded_hearing');
});

it('is for the worker only', function (string $role) {
    hrmHearing('20 hours');

    expect(hrmRemind($role))->toBe('SQLSTATE 42501');
})->with(['gms_staff', 'gms_citizen']);

it('runs from the command and the action, as the worker', function () {
    hrmHearing('20 hours');

    $this->artisan('gms:hearing-reminders')
        ->expectsOutputToContain('Sent 1 hearing reminder(s).')
        ->assertSuccessful();

    expect($this->asRole('gms_worker', null, fn () => app(SendHearingReminders::class)->handle()))->toBe(0);
});
