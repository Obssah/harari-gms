<?php

use App\Actions\Analytics\ScheduledReports;
use App\Actions\Messaging\ListStaffNotices;
use App\Domain\Messaging\StaffNoticeKind;
use App\Models\StaffUser;
use Illuminate\Support\Facades\DB;

/*
| A monthly report ready, in the staff notification centre (C19; issue
| #317; Q117, Q119). Synthetic staff and offices only; the runs are
| written straight into the table at chosen times.
*/

function rrdStaff(string $name, string $role, ?string $office = null): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by, valid_from) VALUES (?, ?, ?, ?, ?, ?, ?)',
        [$id, $role, $office === null ? 'region' : 'office', $office, test()->granter, test()->approver, '2020-01-01 00:00:00+00'],
    );

    return StaffUser::query()->findOrFail($id);
}

/** Runs $callback as gms_staff, as the staff site does, keeping what it writes. */
function rrdAsStaff(Closure $callback): mixed
{
    DB::statement('SET ROLE gms_staff');
    try {
        return $callback();
    } finally {
        DB::statement('RESET ROLE');
    }
}

function rrdSchedule(StaffUser $owner, ?string $office = null): string
{
    return rrdAsStaff(fn (): string => app(ScheduledReports::class)->schedule($owner, $office, 'en', ['pdf']));
}

/** A run of $schedule for $month, built (or skipped) $hoursAgo hours ago. */
function rrdRun(string $schedule, string $month, int $hoursAgo = 1, string $status = 'built'): string
{
    return (string) DB::scalar(
        'INSERT INTO analytics.report_runs (schedule_id, month, status, body, built_at) VALUES (?, ?, ?, ?::jsonb, now() - make_interval(hours => ?)) RETURNING id',
        [$schedule, $month, $status, $status === 'built' ? '{"offices": []}' : null, $hoursAgo],
    );
}

/** @return list<string> the kinds of $user's items through the staff role */
function rrdItems(StaffUser $user): array
{
    return test()->asRole('gms_staff', $user->id, fn (): array => array_map(
        fn (object $r): string => $r->kind.' '.($r->case_id ?? '-').' '.($r->reference ?? '-'),
        DB::select("SELECT kind, case_id, reference FROM messaging.staff_notice_items((now() AT TIME ZONE 'Africa/Addis_Ababa')::date) ORDER BY at, kind"),
    ));
}

function rrdQueue(StaffUser $user, string $cadence, string $at): string
{
    DB::insert(
        "INSERT INTO access.staff_alert_choices (staff_user_id, channel, cadence, locale) VALUES (?, 'email', ?, 'en') ON CONFLICT (staff_user_id) DO NOTHING",
        [$user->id, $cadence],
    );
    DB::scalar("SELECT messaging.queue_staff_alerts_at({$at})");
    $row = DB::selectOne('SELECT status, case_count FROM messaging.staff_alerts WHERE staff_user_id = ? ORDER BY queued_at DESC, id DESC LIMIT 1', [$user->id]);

    return $row === null ? 'none' : "{$row->status} {$row->case_count}";
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Rrd');
    $this->approver = $this->staff('Approver Rrd');
    $this->officeA = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-RRD-A', 'Synthetic office A') RETURNING id");
    $this->officeB = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-RRD-B', 'Synthetic office B') RETURNING id");
    $this->viewer = rrdStaff('Viewer Rrd', 'president_office_viewer');
    $this->headA = rrdStaff('Head A Rrd', 'office_head', $this->officeA);
    $this->headB = rrdStaff('Head B Rrd', 'office_head', $this->officeB);
});

it('tells the owner and each recipient that a report is ready, with no case and no reference', function () {
    $schedule = rrdSchedule($this->headA, $this->officeA);
    rrdAsStaff(fn () => app(ScheduledReports::class)->addRecipient($this->headA, $schedule, $this->viewer->id));
    rrdRun($schedule, '2026-10-01', 24 * 20);
    rrdRun($schedule, '2026-11-01', 2);

    expect(rrdItems($this->headA))->toBe(['report_ready - -', 'report_ready - -'])
        ->and(rrdItems($this->viewer))->toBe(['report_ready - -', 'report_ready - -'])
        ->and(rrdItems($this->headB))->toBe([]);
});

it('shows it in the centre as a report ready, at the time the run was built', function () {
    $run = rrdRun(rrdSchedule($this->viewer), '2026-11-01', 3);
    $list = (new ListStaffNotices)->handle($this->viewer);

    expect($list['unread'])->toBe(1)
        ->and($list['items'])->toHaveCount(1)
        ->and($list['items'][0])->toMatchArray([
            'kind' => StaffNoticeKind::ReportReady,
            'case_id' => null,
            'reference' => null,
            'level' => null,
            'unread' => true,
        ])
        ->and($list['items'][0]['at'])->toBe((string) DB::scalar('SELECT built_at::text FROM analytics.report_runs WHERE id = ?', [$run]));
});

it('says nothing of a skipped run, or of one built more than 30 days ago', function () {
    $schedule = rrdSchedule($this->viewer);
    rrdRun($schedule, '2026-09-01', 24 * 31);
    rrdRun($schedule, '2026-10-01', 2, 'skipped');

    expect(rrdItems($this->viewer))->toBe([]);
});

it('keeps it from whoever can no longer read the report', function () {
    $schedule = rrdSchedule($this->headA, $this->officeA);
    rrdAsStaff(fn () => app(ScheduledReports::class)->addRecipient($this->headA, $schedule, $this->viewer->id));
    rrdRun($schedule, '2026-11-01');
    DB::update("UPDATE access.role_assignments SET valid_to = now() - interval '1 minute' WHERE staff_user_id IN (?, ?)", [$this->headA->id, $this->viewer->id]);

    expect(rrdItems($this->headA))->toBe([])
        ->and(rrdItems($this->viewer))->toBe([]);
});

it('counts each ready report as one in an alert, beside the distinct cases', function () {
    $mine = rrdSchedule($this->viewer);
    $theirs = rrdSchedule($this->headA, $this->officeA);
    rrdAsStaff(fn () => app(ScheduledReports::class)->addRecipient($this->headA, $theirs, $this->viewer->id));
    rrdRun($mine, '2026-11-01', 2);
    rrdRun($theirs, '2026-11-01', 2);
    DB::insert("INSERT INTO access.staff_notice_reads (staff_user_id, seen_until) VALUES (?, now() - interval '1 day')", [$this->viewer->id]);

    expect(rrdQueue($this->viewer, 'immediate', "now() + interval '1 minute'"))->toBe('queued 2')
        ->and(rrdQueue($this->viewer, 'immediate', "now() + interval '2 hours'"))->toBe('queued 2')
        ->and((int) DB::scalar('SELECT count(*) FROM messaging.staff_alerts WHERE staff_user_id = ?', [$this->viewer->id]))->toBe(1);
});

it('leaves a seen report out of the daily digest, which is then empty', function () {
    rrdRun(rrdSchedule($this->viewer), '2026-11-01', 2);
    DB::insert('INSERT INTO access.staff_notice_reads (staff_user_id, seen_until) VALUES (?, now())', [$this->viewer->id]);

    expect(rrdQueue($this->viewer, 'daily', "((now() AT TIME ZONE 'Africa/Addis_Ababa')::date + 1 + time '07:30') AT TIME ZONE 'Africa/Addis_Ababa'"))->toBe('empty 0');
});
