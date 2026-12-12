<?php

use App\Actions\Messaging\ListStaffNotices;
use App\Domain\Messaging\StaffNoticeKind;
use App\Models\StaffUser;
use Illuminate\Support\Facades\DB;

/*
| Case tasks, hearings and field visits in the staff notification centre
| (C05e part b; issue #337; Q128, Q129). Synthetic staff and cases only;
| the tasks are written straight into the table at chosen days.
*/

/** A member of staff with $role in the office. */
function tknStaff(string $name, string $role = 'case_officer'): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by, valid_from) VALUES (?, ?, ?, ?, ?, ?, ?)',
        [$id, $role, 'office', test()->office, test()->granter, test()->approver, '2020-01-01 00:00:00+00'],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, test()->office]);

    return StaffUser::query()->findOrFail($id);
}

/** The Addis Ababa day $days from today, Y-m-d. */
function tknDay(int $days = 0): string
{
    return (string) DB::scalar("SELECT ((now() AT TIME ZONE 'Africa/Addis_Ababa')::date + ?::integer)::text", [$days]);
}

/**
 * A task on $case for $assignee, added by $by $daysAgo days ago and due $dueIn days from today.
 *
 * @param  array<string, mixed>  $more
 */
function tknTask(string $case, StaffUser $assignee, StaffUser $by, int $dueIn = 2, int $daysAgo = 0, array $more = []): string
{
    $row = $more + [
        'case_id' => $case, 'kind' => 'task', 'title' => 'Ask the kebele for the land register',
        'assignee_staff_id' => $assignee->id, 'due_on' => tknDay($dueIn),
        'created_by' => $by->id, 'created_role' => 'case_officer',
        'created_at' => DB::scalar('SELECT (now() - make_interval(days => ?))::text', [$daysAgo]),
    ];
    $columns = implode(', ', array_keys($row));
    $marks = implode(', ', array_fill(0, count($row), '?'));

    return (string) DB::scalar("INSERT INTO cases.tasks ({$columns}) VALUES ({$marks}) RETURNING id", array_values($row));
}

/** @return list<string> $user's items through the staff role, as "kind reference", oldest first */
function tknItems(StaffUser $user, int $dayOffset = 0): array
{
    return test()->asRole('gms_staff', $user->id, fn (): array => array_map(
        fn (object $r): string => $r->kind.' '.($r->reference ?? '-'),
        DB::select('SELECT kind, reference FROM messaging.staff_notice_items(?::date) ORDER BY at, kind, reference', [tknDay($dayOffset)]),
    ));
}

function tknQueue(StaffUser $user, string $cadence, string $at): string
{
    DB::insert(
        "INSERT INTO access.staff_alert_choices (staff_user_id, channel, cadence, locale) VALUES (?, 'email', ?, 'en') ON CONFLICT (staff_user_id) DO NOTHING",
        [$user->id, $cadence],
    );
    DB::scalar("SELECT messaging.queue_staff_alerts_at({$at})");
    $row = DB::selectOne('SELECT status, case_count FROM messaging.staff_alerts WHERE staff_user_id = ? ORDER BY queued_at DESC, id DESC LIMIT 1', [$user->id]);

    return $row === null ? 'none' : "{$row->status} {$row->case_count}";
}

/** Tomorrow at 07:30 in Addis Ababa, as SQL. */
function tknTomorrowMorning(): string
{
    return "((now() AT TIME ZONE 'Africa/Addis_Ababa')::date + 1 + time '07:30') AT TIME ZONE 'Africa/Addis_Ababa'";
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Tkn');
    $this->approver = $this->staff('Approver Tkn');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-TKN-A', 'Synthetic office A') RETURNING id");
    $this->officer = tknStaff('Officer Tkn');
    $this->colleague = tknStaff('Colleague Tkn');
    $this->supervisor = tknStaff('Supervisor Tkn', 'supervisor');
    $this->case = $this->case('HR-2026-TKN01', $this->office);
    $this->otherCase = $this->case('HR-2026-TKN02', $this->office);
});

it('tells the assignee of a task someone else gave them, and nobody else', function () {
    tknTask($this->case, $this->colleague, $this->officer);
    tknTask($this->otherCase, $this->colleague, $this->officer, 0);

    expect(tknItems($this->colleague))->toBe(['task_due HR-2026-TKN02', 'task_assigned HR-2026-TKN01', 'task_assigned HR-2026-TKN02'])
        ->and(tknItems($this->officer))->toBe([])
        ->and(tknItems($this->supervisor))->toBe([]);
});

it('says nothing of a task someone gave themselves until its day comes', function () {
    tknTask($this->case, $this->officer, $this->officer, 1);

    expect(tknItems($this->officer))->toBe([])
        ->and(tknItems($this->officer, 1))->toBe(['task_due HR-2026-TKN01']);
});

it('lists a task due on its Addis Ababa day and while it is overdue, and not before', function () {
    tknTask($this->case, $this->officer, $this->officer, 0);
    tknTask($this->otherCase, $this->officer, $this->officer, -3, 40);
    tknTask($this->otherCase, $this->officer, $this->officer, 1);

    expect(tknItems($this->officer))->toBe(['task_due HR-2026-TKN02', 'task_due HR-2026-TKN01']);
});

it('keeps a given task for 30 days, and a due one while it stays open', function () {
    tknTask($this->case, $this->colleague, $this->officer, 5, 29);
    tknTask($this->otherCase, $this->colleague, $this->officer, 5, 31);
    tknTask($this->otherCase, $this->colleague, $this->officer, -40, 50);

    expect(tknItems($this->colleague))->toBe(['task_due HR-2026-TKN02', 'task_assigned HR-2026-TKN01']);
});

it('drops a task once it is done or cancelled', function () {
    $closed = ['outcome' => 'Spoke to the kebele', 'closed_by' => $this->colleague->id, 'closed_role' => 'case_officer', 'closed_at' => now()];
    tknTask($this->case, $this->colleague, $this->officer, -1, 1, $closed + ['status' => 'done']);
    tknTask($this->otherCase, $this->colleague, $this->officer, 0, 1, $closed + ['status' => 'cancelled']);

    expect(tknItems($this->colleague))->toBe([]);
});

it('says nothing of a task on a case the assignee can no longer see', function () {
    tknTask($this->case, $this->colleague, $this->officer, 0);
    tknTask($this->otherCase, $this->colleague, $this->officer, 0);
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $this->colleague->id]);

    expect(tknItems($this->colleague))->toBe(['task_due HR-2026-TKN02', 'task_assigned HR-2026-TKN02'])
        ->and(tknQueue($this->colleague, 'daily', tknTomorrowMorning()))->toBe('queued 1');
});

it('shows them in the centre with the case and its reference, the due one at the start of its day', function () {
    $given = tknTask($this->case, $this->colleague, $this->officer, 3, 1);
    tknTask($this->otherCase, $this->colleague, $this->colleague, 0, 2);
    $list = (new ListStaffNotices)->handle($this->colleague);

    expect($list['unread'])->toBe(2)
        ->and($list['items'])->toHaveCount(2)
        ->and($list['items'][0])->toMatchArray([
            'kind' => StaffNoticeKind::TaskDue,
            'case_id' => $this->otherCase,
            'reference' => 'HR-2026-TKN02',
            'level' => null,
            'unread' => true,
        ])
        ->and($list['items'][0]['at'])->toBe((string) DB::scalar("SELECT (?::date::timestamp AT TIME ZONE 'Africa/Addis_Ababa')::text", [tknDay()]))
        ->and($list['items'][1])->toMatchArray([
            'kind' => StaffNoticeKind::TaskAssigned,
            'case_id' => $this->case,
            'reference' => 'HR-2026-TKN01',
        ])
        ->and($list['items'][1]['at'])->toBe((string) DB::scalar('SELECT created_at::text FROM cases.tasks WHERE id = ?', [$given]));
});

it('counts a case with a task due in the daily digest even once seen, and a seen given task not at all', function () {
    tknTask($this->case, $this->colleague, $this->officer, 0, 1);
    tknTask($this->otherCase, $this->colleague, $this->officer, 9, 1);
    DB::insert('INSERT INTO access.staff_notice_reads (staff_user_id, seen_until) VALUES (?, now())', [$this->colleague->id]);

    expect(tknQueue($this->colleague, 'daily', tknTomorrowMorning()))->toBe('queued 1');
});

it('leaves the daily digest empty when no task is due and the given ones were seen', function () {
    tknTask($this->case, $this->colleague, $this->officer, 9, 1);
    DB::insert('INSERT INTO access.staff_notice_reads (staff_user_id, seen_until) VALUES (?, now())', [$this->colleague->id]);

    expect(tknQueue($this->colleague, 'daily', tknTomorrowMorning()))->toBe('empty 0');
});

it('alerts at once of a newly given task, counting each case once', function () {
    tknTask($this->case, $this->colleague, $this->officer, 0);
    tknTask($this->case, $this->colleague, $this->supervisor, 4);
    DB::insert("INSERT INTO access.staff_notice_reads (staff_user_id, seen_until) VALUES (?, now() - interval '1 day')", [$this->colleague->id]);

    expect(tknQueue($this->colleague, 'immediate', "now() + interval '1 minute'"))->toBe('queued 1')
        ->and(tknQueue($this->colleague, 'immediate', "now() + interval '2 hours'"))->toBe('queued 1')
        ->and((int) DB::scalar('SELECT count(*) FROM messaging.staff_alerts WHERE staff_user_id = ?', [$this->colleague->id]))->toBe(1);
});
