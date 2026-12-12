<?php

use App\Actions\Analytics\RefreshCaseFacts;
use App\Actions\Analytics\ScheduledReports;
use App\Domain\Analytics\ReportNotFound;
use App\Domain\Analytics\ReportScheduleRefused;
use App\Models\StaffUser;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/*
| Scheduled reports, part a (C19; issue #313; Q117), run as gms_staff as the
| staff site does. Synthetic staff, offices and cases only. The worker's
| build is called at chosen times in 2027, after the schedules exist.
*/

const SCR_IP = '192.0.2.74';

/** A staff member with one role in force from 2020, for the region or one office. */
function scrStaff(string $name, string $role, ?string $office = null): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by, valid_from) VALUES (?, ?, ?, ?, ?, ?, ?)',
        [$id, $role, $office === null ? 'region' : 'office', $office, test()->granter, test()->approver, '2020-01-01 00:00:00+00'],
    );

    return StaffUser::query()->findOrFail($id);
}

/** Ends every role of $user at $at. */
function scrEndRoles(StaffUser $user, string $at = '2021-01-01 00:00:00+00'): void
{
    DB::update('UPDATE access.role_assignments SET valid_to = ? WHERE staff_user_id = ?', [$at, $user->id]);
}

/** Runs $callback as gms_staff, as the staff site does, keeping what it writes. */
function scrAsStaff(Closure $callback): mixed
{
    DB::statement('SET ROLE gms_staff');
    try {
        return $callback();
    } finally {
        DB::statement('RESET ROLE');
    }
}

function scrReports(): ScheduledReports
{
    return app(ScheduledReports::class);
}

/** @param  list<string>  $formats */
function scrSchedule(StaffUser $by, ?string $office = null, string $locale = 'en', array $formats = ['pdf']): string
{
    return scrAsStaff(fn (): string => scrReports()->schedule($by, $office, $locale, $formats, SCR_IP));
}

/** The worker's build as at $at; returns the runs made. */
function scrBuild(string $at): int
{
    app(RefreshCaseFacts::class)->handle();

    return (int) DB::scalar('SELECT analytics.build_reports_at(?::timestamptz)', [$at]);
}

/** $count cases at $office filed on $filed (Addis Ababa), straight into the table. */
function scrCases(int $count, string $office, string $filed = '2027-03-10 09:00:00+03'): void
{
    static $n = 0;
    DB::statement('SET LOCAL session_replication_role = replica');
    for ($i = 0; $i < $count; $i++) {
        $n++;
        DB::insert(
            "INSERT INTO cases.cases (reference, created_at, state, channel, lead_office_id) VALUES (?, ?, 'registered', 'web', ?)",
            [sprintf('GMS-2027-%06d', 900000 + $n), $filed, $office],
        );
    }
    DB::statement('SET LOCAL session_replication_role = origin');
}

/** @return list<object{action: string, actor_role: ?string, data: string, source_ip: ?string, subject: string}> */
function scrAudit(string $prefix = 'report.'): array
{
    /** @var list<object{action: string, actor_role: ?string, data: string, source_ip: ?string, subject: string}> $rows */
    $rows = DB::select('SELECT action, actor_role, data::text AS data, host(source_ip) AS source_ip, subject FROM audit.events WHERE action LIKE ? ORDER BY id', [$prefix.'%']);

    return $rows;
}

function scrCode(Closure $callback): string
{
    try {
        DB::transaction(fn () => $callback());
    } catch (QueryException $e) {
        return (string) $e->getCode();
    }

    return '';
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Scr');
    $this->approver = $this->staff('Approver Scr');
    DB::statement('DELETE FROM directory.offices');
    $this->officeA = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-SCR-A', 'Synthetic office A') RETURNING id");
    $this->officeB = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-SCR-B', 'Synthetic office B') RETURNING id");
    $this->officeC = (string) DB::scalar("INSERT INTO directory.offices (code, name, active) VALUES ('OFF-SCR-C', 'Synthetic office C', false) RETURNING id");
    $this->viewer = scrStaff('Viewer Scr', 'president_office_viewer');
    $this->viewer2 = scrStaff('Another Viewer Scr', 'president_office_viewer');
    $this->headA = scrStaff('Head A Scr', 'office_head', $this->officeA);
    $this->headB = scrStaff('Head B Scr', 'office_head', $this->officeB);
});

it('lets the President\'s Office viewer schedule a report for the region, on the audit chain', function () {
    $id = scrSchedule($this->viewer, null, 'am', ['pdf', 'docx', 'pdf']);

    $mine = scrAsStaff(fn () => scrReports()->schedules($this->viewer));
    $audit = scrAudit();

    expect($mine)->toHaveCount(1)
        ->and($mine[0])->toMatchArray(['id' => $id, 'office_id' => null, 'office_name' => null, 'locale' => 'am', 'formats' => ['docx', 'pdf'], 'stopped_at' => null, 'recipients' => []])
        ->and($audit)->toHaveCount(1)
        ->and($audit[0]->action)->toBe('report.scheduled')
        ->and($audit[0]->actor_role)->toBe('president_office_viewer')
        ->and($audit[0]->subject)->toBe('analytics.report_schedules:'.$id)
        ->and($audit[0]->source_ip)->toBe(SCR_IP)
        ->and(json_decode($audit[0]->data, true))->toBe(['locale' => 'am', 'office' => null, 'formats' => ['docx', 'pdf']])
        ->and(scrAsStaff(fn () => scrReports()->schedules($this->headA)))->toBe([]);
});

it('lets an office head schedule a report for their own office only', function () {
    $id = scrSchedule($this->headA, $this->officeA);

    expect(scrAsStaff(fn () => scrReports()->schedules($this->headA))[0])->toMatchArray(['id' => $id, 'office_id' => $this->officeA, 'office_name' => 'Synthetic office A'])
        ->and(scrAudit()[0]->actor_role)->toBe('office_head')
        ->and(fn () => scrSchedule($this->headA))->toThrow(ReportScheduleRefused::class, 'Only the President\'s Office viewer, or an office head for their office, schedules or changes this report.')
        ->and(fn () => scrSchedule($this->headA, $this->officeB))->toThrow(ReportScheduleRefused::class)
        ->and(scrSchedule($this->viewer, $this->officeB))->toBeString();
});

it('records the viewer role when someone is both the viewer and the office head', function () {
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by, valid_from) VALUES (?, 'office_head', 'office', ?, ?, ?, '2020-01-01')",
        [$this->viewer->id, $this->officeA, $this->granter, $this->approver],
    );
    scrSchedule($this->viewer, $this->officeA);

    expect(scrAudit()[0]->actor_role)->toBe('president_office_viewer');
});

it('refuses staff without a reporting role in force', function () {
    $supervisor = scrStaff('Supervisor Scr', 'supervisor');
    $officeViewer = scrStaff('Office Viewer Scr', 'president_office_viewer', $this->officeA);
    $ended = scrStaff('Ended Scr', 'president_office_viewer');
    scrEndRoles($ended);
    $disabled = scrStaff('Disabled Scr', 'president_office_viewer');
    DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = now() WHERE id = ?", [$disabled->id]);

    foreach ([$supervisor, $ended, $disabled] as $who) {
        expect(fn () => scrSchedule($who))->toThrow(ReportScheduleRefused::class);
    }
    expect(fn () => scrSchedule($officeViewer, $this->officeA))->toThrow(ReportScheduleRefused::class)
        ->and(DB::scalar('SELECT count(*) FROM analytics.report_schedules'))->toBe(0);
});

it('schedules for an active office only', function () {
    expect(fn () => scrSchedule($this->viewer, $this->officeC))->toThrow(ReportNotFound::class, 'No office has that id.')
        ->and(fn () => scrSchedule($this->viewer, '00000000-0000-7000-8000-000000000000'))->toThrow(ReportNotFound::class, 'No office has that id.')
        ->and(fn () => scrSchedule($this->viewer, 'office-a'))->toThrow(ReportNotFound::class, 'No office has that id.');
});

it('needs a language and PDF, DOCX or both', function (string $locale, array $formats) {
    expect(fn () => scrSchedule($this->viewer, null, $locale, $formats))
        ->toThrow(InvalidArgumentException::class, 'A report needs a language (har, om, am or en) and PDF, DOCX or both.');
})->with([
    'unknown language' => ['fr', ['pdf']],
    'no format' => ['en', []],
    'unknown format' => ['har', ['pdf', 'xlsx']],
]);

it('refuses odd formats at the database too', function () {
    $call = fn (string $formats) => scrCode(fn () => $this->asRole('gms_staff', $this->viewer->id, fn () => DB::select(
        'SELECT analytics.schedule_report(NULL, ?, ?::text[], NULL)', ['om', $formats],
    )));

    expect($call('{}'))->toBe('23514')
        ->and($call('{pdf,xlsx}'))->toBe('23514')
        ->and($call('{pdf,NULL}'))->toBe('23514')
        ->and($call('{docx,pdf}'))->toBe('');
});

it('keeps one live schedule per owner and scope', function () {
    $region = scrSchedule($this->viewer);
    scrSchedule($this->viewer, $this->officeA);
    scrSchedule($this->viewer2);

    expect(fn () => scrSchedule($this->viewer, null, 'om', ['docx']))
        ->toThrow(ReportScheduleRefused::class, 'You already have a live report for this scope; change it instead.')
        ->and(fn () => scrSchedule($this->viewer, $this->officeA))->toThrow(ReportScheduleRefused::class);

    scrAsStaff(fn () => scrReports()->stop($this->viewer, $region, SCR_IP));
    expect(scrSchedule($this->viewer))->toBeString();
});

it('lets the owner change the language and formats of a live schedule', function () {
    $id = scrSchedule($this->viewer);
    scrAsStaff(fn () => scrReports()->change($this->viewer, $id, 'har', ['docx'], SCR_IP));

    $audit = scrAudit('report.schedule_changed');
    expect(scrAsStaff(fn () => scrReports()->schedules($this->viewer))[0])->toMatchArray(['locale' => 'har', 'formats' => ['docx']])
        ->and($audit)->toHaveCount(1)
        ->and(json_decode($audit[0]->data, true))->toBe(['locale' => 'har', 'formats' => ['docx'], 'previous' => ['locale' => 'en', 'formats' => ['pdf']]])
        ->and(fn () => scrAsStaff(fn () => scrReports()->change($this->viewer, $id, 'har', ['docx'])))->toThrow(InvalidArgumentException::class, 'Give a new language or new formats.')
        ->and(fn () => scrAsStaff(fn () => scrReports()->change($this->viewer2, $id, 'om', ['docx'])))->toThrow(ReportNotFound::class, 'No report schedule has that id.')
        ->and(fn () => scrAsStaff(fn () => scrReports()->change($this->viewer, 'nope', 'om', ['docx'])))->toThrow(ReportNotFound::class, 'No report schedule has that id.');

    scrAsStaff(fn () => scrReports()->change($this->viewer, $id, 'har', ['pdf', 'docx']));
    expect(scrAsStaff(fn () => scrReports()->schedules($this->viewer))[0]['formats'])->toBe(['docx', 'pdf']);
});

it('refuses changes once the owner\'s role has ended or the schedule is stopped', function () {
    $id = scrSchedule($this->viewer);
    $office = scrSchedule($this->headA, $this->officeA);
    scrAsStaff(fn () => scrReports()->stop($this->viewer, $id));

    expect(fn () => scrAsStaff(fn () => scrReports()->change($this->viewer, $id, 'om', ['pdf'])))->toThrow(ReportScheduleRefused::class, 'This report schedule is stopped.')
        ->and(fn () => scrAsStaff(fn () => scrReports()->addRecipient($this->viewer, $id, $this->viewer2->id)))->toThrow(ReportScheduleRefused::class, 'This report schedule is stopped.');

    scrEndRoles($this->headA);
    expect(fn () => scrAsStaff(fn () => scrReports()->change($this->headA, $office, 'om', ['pdf'])))
        ->toThrow(ReportScheduleRefused::class, 'Only the President\'s Office viewer, or an office head for their office, schedules or changes this report.');
});

it('lets the owner stop a schedule once, even after their role has ended', function () {
    $id = scrSchedule($this->headA, $this->officeA);
    scrEndRoles($this->headA);
    scrAsStaff(fn () => scrReports()->stop($this->headA, $id, SCR_IP));

    $audit = scrAudit('report.stopped');
    expect(scrAsStaff(fn () => scrReports()->schedules($this->headA))[0]['stopped_at'])->not->toBeNull()
        ->and($audit)->toHaveCount(1)
        ->and($audit[0]->actor_role)->toBeNull()
        ->and($audit[0]->source_ip)->toBe(SCR_IP)
        ->and(fn () => scrAsStaff(fn () => scrReports()->stop($this->headA, $id)))->toThrow(ReportScheduleRefused::class, 'This report schedule is stopped.')
        ->and(fn () => scrAsStaff(fn () => scrReports()->stop($this->viewer, $id)))->toThrow(ReportNotFound::class, 'No report schedule has that id.');
});

it('keeps a distribution list of staff who can read the scope', function () {
    $region = scrSchedule($this->viewer);
    $office = scrSchedule($this->viewer, $this->officeA);
    $add = fn (string $schedule, string $staff) => scrAsStaff(fn () => scrReports()->addRecipient($this->viewer, $schedule, $staff, SCR_IP));

    $add($region, $this->viewer2->id);
    $add($office, $this->headA->id);
    $add($office, $this->viewer2->id);

    $mine = scrAsStaff(fn () => scrReports()->schedules($this->viewer));
    $byId = array_column($mine, null, 'id');
    expect($byId[$region]['recipients'])->toBe([['id' => $this->viewer2->id, 'name' => 'Another Viewer Scr']])
        ->and($byId[$office]['recipients'])->toBe([['id' => $this->viewer2->id, 'name' => 'Another Viewer Scr'], ['id' => $this->headA->id, 'name' => 'Head A Scr']])
        ->and(fn () => $add($region, $this->headA->id))->toThrow(InvalidArgumentException::class, 'A recipient must be able to read the report\'s scope themselves.')
        ->and(fn () => $add($office, $this->headB->id))->toThrow(InvalidArgumentException::class, 'A recipient must be able to read the report\'s scope themselves.')
        ->and(fn () => $add($office, '00000000-0000-7000-8000-000000000000'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $add($office, 'someone'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $add($office, $this->headA->id))->toThrow(ReportScheduleRefused::class, 'That person is already on the distribution list.')
        ->and(fn () => $add($office, $this->viewer->id))->toThrow(ReportScheduleRefused::class, 'The owner always receives the report.')
        ->and(fn () => scrAsStaff(fn () => scrReports()->addRecipient($this->headA, $office, $this->viewer2->id)))->toThrow(ReportNotFound::class);

    $added = scrAudit('report.recipient_added');
    expect($added)->toHaveCount(3)
        ->and(json_decode($added[1]->data, true))->toBe(['staff' => $this->headA->id])
        ->and($added[1]->actor_role)->toBe('president_office_viewer');

    scrAsStaff(fn () => scrReports()->removeRecipient($this->viewer, $office, $this->headA->id, SCR_IP));
    $removed = scrAudit('report.recipient_removed');
    expect($removed)->toHaveCount(1)
        ->and(json_decode($removed[0]->data, true))->toBe(['staff' => $this->headA->id])
        ->and(array_column(scrAsStaff(fn () => scrReports()->schedules($this->viewer)), null, 'id')[$office]['recipients'])->toHaveCount(1)
        ->and(fn () => scrAsStaff(fn () => scrReports()->removeRecipient($this->viewer, $office, $this->headA->id)))->toThrow(ReportNotFound::class, 'That person is not on the distribution list.')
        ->and(fn () => scrAsStaff(fn () => scrReports()->removeRecipient($this->viewer, $office, 'someone')))->toThrow(ReportNotFound::class, 'That person is not on the distribution list.')
        ->and(fn () => scrAsStaff(fn () => scrReports()->removeRecipient($this->viewer2, $office, $this->viewer2->id)))->toThrow(ReportNotFound::class, 'No report schedule has that id.');
});

it('builds last month\'s report of each live schedule once, as a snapshot of the scorecards', function () {
    $region = scrSchedule($this->viewer, null, 'om', ['pdf', 'docx']);
    $office = scrSchedule($this->headA, $this->officeA);
    $stopped = scrSchedule($this->headB, $this->officeB);
    scrAsStaff(fn () => scrReports()->stop($this->headB, $stopped));
    scrCases(6, $this->officeA);
    scrCases(7, $this->officeB);
    scrCases(5, $this->officeA, '2027-02-10 09:00:00+03');
    scrCases(5, $this->officeA, '2027-04-01 01:00:00+03');

    // 00:30 on 1 April in Addis Ababa is still 31 March in UTC
    expect(scrBuild('2027-04-01 00:30:00+03'))->toBe(2)
        ->and(scrBuild('2027-04-20 00:30:00+03'))->toBe(0);

    expect(DB::scalar("SELECT bool_and(built_at = '2027-04-01 00:30:00+03') FROM analytics.report_runs"))->toBeTrue();

    /** @var list<object{schedule_id: string, month: string, status: string, body: string, built_at: string}> $runs */
    $runs = DB::select('SELECT schedule_id, month::text AS month, status, body::text AS body, built_at FROM analytics.report_runs ORDER BY schedule_id = ? DESC', [$region]);
    $regionBody = json_decode($runs[0]->body, true);
    $officeBody = json_decode($runs[1]->body, true);

    expect($runs)->toHaveCount(2)
        ->and([$runs[0]->schedule_id, $runs[0]->month, $runs[0]->status])->toBe([$region, '2027-03-01', 'built'])
        ->and([$runs[1]->schedule_id, $runs[1]->month])->toBe([$office, '2027-03-01'])
        ->and($regionBody['month'])->toBe('2027-03-01')
        ->and($regionBody['facts_built_at'])->not->toBeNull()
        ->and(array_column($regionBody['offices'], 'office_name'))->toBe(['Synthetic office A', 'Synthetic office B', 'Synthetic office C'])
        // office C has no case, so its count and the smallest shown one (A) are hidden
        ->and(array_column($regionBody['offices'], 'filed'))->toBe([null, 7, null])
        ->and($regionBody['offices'][0])->toHaveKeys(['office_id', 'office_active', 'still_open', 'on_time_rate', 'mean_rating', 'appeal_rate', 'overturn_rate', 'actions_open', 'actions_overdue', 'actions_done', 'actions_done_late', 'actions_dropped'])
        ->and(array_column($officeBody['offices'], 'office_id'))->toBe([$this->officeA])
        ->and($officeBody['offices'][0]['filed'])->toBe(6);

    $built = scrAudit('report.built');
    expect($built)->toHaveCount(2)
        ->and($built[0]->actor_role)->toBeNull()
        ->and(json_decode($built[0]->data, true))->toBe(['month' => '2027-03-01', 'schedule' => $region]);
});

it('hides small counts in a one-office report', function () {
    $office = scrSchedule($this->headA, $this->officeA);
    scrCases(4, $this->officeA);
    scrBuild('2027-04-02 09:00:00+03');

    $body = json_decode((string) DB::scalar('SELECT body::text FROM analytics.report_runs WHERE schedule_id = ?', [$office]), true);
    expect($body['offices'][0]['filed'])->toBeNull();
});

it('records the run as skipped when the owner no longer holds a role for the scope', function () {
    $office = scrSchedule($this->headA, $this->officeA);
    $region = scrSchedule($this->viewer);
    scrAsStaff(fn () => scrReports()->addRecipient($this->headA, $office, $this->viewer->id));
    scrEndRoles($this->headA, '2027-03-15 00:00:00+03');

    expect(scrBuild('2027-04-01 06:00:00+03'))->toBe(2);

    /** @var object{status: string, body: ?string} $run */
    $run = DB::selectOne('SELECT status, body::text AS body FROM analytics.report_runs WHERE schedule_id = ?', [$office]);
    expect($run->status)->toBe('skipped')
        ->and($run->body)->toBeNull()
        ->and(scrAudit('report.skipped'))->toHaveCount(1)
        ->and(array_column(scrAsStaff(fn () => scrReports()->reports($this->viewer)), 'schedule_id'))->toBe([$region]);
});

it('builds only schedules that existed at the time', function () {
    scrSchedule($this->viewer);

    expect(scrBuild('2026-01-15 09:00:00+03'))->toBe(0)
        ->and(DB::scalar('SELECT count(*) FROM analytics.report_runs'))->toBe(0);
});

it('shows the owner and the recipients the reports they can read now', function () {
    $region = scrSchedule($this->viewer, null, 'har', ['docx']);
    $office = scrSchedule($this->headA, $this->officeA);
    scrAsStaff(fn () => scrReports()->addRecipient($this->viewer, $region, $this->viewer2->id));
    scrAsStaff(fn () => scrReports()->addRecipient($this->headA, $office, $this->viewer->id));
    scrCases(5, $this->officeA);
    scrBuild('2027-04-01 06:00:00+03');
    scrBuild('2027-05-01 06:00:00+03');

    $forViewer = scrAsStaff(fn () => scrReports()->reports($this->viewer));
    expect(array_map(fn (array $r): array => [$r['month'], $r['office_name'], $r['owned']], $forViewer))->toBe([
        ['2027-04-01', null, true], ['2027-04-01', 'Synthetic office A', false],
        ['2027-03-01', null, true], ['2027-03-01', 'Synthetic office A', false],
    ])
        ->and($forViewer[0])->toMatchArray(['schedule_id' => $region, 'locale' => 'har', 'formats' => ['docx'], 'status' => 'built'])
        ->and(scrAsStaff(fn () => scrReports()->reports($this->viewer2)))->toHaveCount(2)
        ->and(scrAsStaff(fn () => scrReports()->reports($this->headB)))->toBe([]);

    $report = scrAsStaff(fn () => scrReports()->open($this->viewer2, $forViewer[2]['id']));
    expect($report)->toMatchArray(['id' => $forViewer[2]['id'], 'office_id' => null, 'month' => '2027-03-01', 'locale' => 'har', 'formats' => ['docx']])
        ->and($report['body']['month'])->toBe('2027-03-01')
        ->and(array_column($report['body']['offices'], 'filed'))->toBe([5, null, null]);

    // a recipient whose role has ended reads nothing, and an outsider cannot open a report
    scrEndRoles($this->viewer2);
    expect(scrAsStaff(fn () => scrReports()->reports($this->viewer2)))->toBe([])
        ->and(fn () => scrAsStaff(fn () => scrReports()->open($this->viewer2, $forViewer[2]['id'])))->toThrow(ReportNotFound::class, 'No report has that id.')
        ->and(fn () => scrAsStaff(fn () => scrReports()->open($this->headB, $forViewer[1]['id'])))->toThrow(ReportNotFound::class, 'No report has that id.')
        ->and(fn () => scrAsStaff(fn () => scrReports()->open($this->viewer, 'report')))->toThrow(ReportNotFound::class, 'No report has that id.')
        ->and(scrAsStaff(fn () => scrReports()->open($this->headA, $forViewer[1]['id']))['office_name'])->toBe('Synthetic office A');
});

it('lets the owner see a skipped run but not open it', function () {
    $office = scrSchedule($this->headA, $this->officeA);
    scrEndRoles($this->headA, '2027-03-15 00:00:00+03');
    scrBuild('2027-04-01 06:00:00+03');
    DB::update('UPDATE access.role_assignments SET valid_to = NULL WHERE staff_user_id = ?', [$this->headA->id]);

    $reports = scrAsStaff(fn () => scrReports()->reports($this->headA));
    expect($reports)->toHaveCount(1)
        ->and($reports[0])->toMatchArray(['schedule_id' => $office, 'status' => 'skipped', 'owned' => true])
        ->and(fn () => scrAsStaff(fn () => scrReports()->open($this->headA, $reports[0]['id'])))->toThrow(ReportNotFound::class, 'No report has that id.');
});

it('keeps the schedules, the list and the runs safe from direct change', function () {
    $id = scrSchedule($this->viewer);
    scrAsStaff(fn () => scrReports()->addRecipient($this->viewer, $id, $this->viewer2->id));
    scrBuild('2027-04-01 06:00:00+03');

    expect(scrCode(fn () => DB::update('UPDATE analytics.report_schedules SET owner_id = ?', [$this->viewer2->id])))->toBe('55000')
        ->and(scrCode(fn () => DB::update('UPDATE analytics.report_schedules SET office_id = ?', [$this->officeA])))->toBe('55000')
        ->and(scrCode(fn () => DB::update("UPDATE analytics.report_schedules SET created_at = '2027-01-01'")))->toBe('55000')
        ->and(scrCode(fn () => DB::delete('DELETE FROM analytics.report_schedules')))->toBe('55000')
        ->and(scrCode(fn () => DB::update("UPDATE analytics.report_schedules SET locale = 'om'")))->toBe('')
        ->and(scrCode(fn () => DB::update('UPDATE analytics.report_recipients SET added_at = now()')))->toBe('42501')
        ->and(scrCode(fn () => DB::update("UPDATE analytics.report_runs SET status = 'skipped', body = NULL")))->toBe('42501')
        ->and(scrCode(fn () => DB::delete('DELETE FROM analytics.report_runs')))->toBe('42501')
        ->and(scrCode(fn () => DB::statement('TRUNCATE analytics.report_runs')))->toBe('42501')
        ->and(scrCode(fn () => DB::statement('TRUNCATE analytics.report_recipients')))->toBe('42501')
        ->and(scrCode(fn () => DB::statement('TRUNCATE analytics.report_schedules CASCADE')))->toBe('42501')
        ->and(scrCode(fn () => DB::insert("INSERT INTO analytics.report_runs (schedule_id, month, status, built_at) VALUES (?, '2027-05-01', 'built', now())", [$id])))->toBe('23514')
        ->and(scrCode(fn () => DB::insert("INSERT INTO analytics.report_runs (schedule_id, month, status, built_at) VALUES (?, '2027-05-02', 'skipped', now())", [$id])))->toBe('23514')
        ->and(scrCode(fn () => DB::insert("INSERT INTO analytics.report_runs (schedule_id, month, status, built_at) VALUES (?, '2027-03-01', 'skipped', now())", [$id])))->toBe('23505');

    scrAsStaff(fn () => scrReports()->stop($this->viewer, $id));
    expect(scrCode(fn () => DB::update("UPDATE analytics.report_schedules SET locale = 'am'")))->toBe('55000');
});

it('reaches the tables only through the functions', function () {
    $can = fn (string $role, string $function): bool => (bool) DB::scalar('SELECT has_function_privilege(?, ?, \'EXECUTE\')', [$role, $function]);
    $staffOnly = ['analytics.schedule_report(uuid, text, text[], inet)', 'analytics.change_report_schedule(uuid, text, text[], inet)',
        'analytics.stop_report_schedule(uuid, inet)', 'analytics.add_report_recipient(uuid, uuid, inet)',
        'analytics.remove_report_recipient(uuid, uuid, inet)', 'analytics.my_report_schedules()', 'analytics.my_reports()', 'analytics.report_run(uuid)'];
    $nobody = ['analytics.build_reports_at(timestamptz)', 'analytics.scorecard_rows(date, date, uuid[], date)',
        'analytics.report_role(uuid, uuid, timestamptz)', 'analytics.owned_report_schedule(uuid)', 'analytics.report_owner_role(analytics.report_schedules)'];

    foreach (['gms_staff', 'gms_worker', 'gms_citizen', 'gms_report', 'gms_audit'] as $role) {
        foreach ($staffOnly as $function) {
            expect($can($role, $function))->toBe($role === 'gms_staff', "{$role} {$function}");
        }
        foreach ($nobody as $function) {
            expect($can($role, $function))->toBeFalse("{$role} {$function}");
        }
        expect($can($role, 'analytics.build_reports()'))->toBe($role === 'gms_worker', $role);
        foreach (['report_schedules', 'report_recipients', 'report_runs'] as $table) {
            expect(DB::scalar("SELECT has_table_privilege(?, 'analytics.{$table}', 'SELECT, INSERT, UPDATE, DELETE')", [$role]))->toBeFalse("{$role} {$table}");
        }
    }
    foreach (['report_schedules', 'report_recipients', 'report_runs'] as $table) {
        expect(DB::scalar('SELECT relrowsecurity AND relforcerowsecurity FROM pg_class WHERE oid = ?::regclass', ["analytics.{$table}"]))->toBeTrue($table);
    }
});

it('builds the reports from the daily command and as the worker', function () {
    scrSchedule($this->viewer);

    expect(Artisan::call('gms:reports-build'))->toBe(0)
        ->and(Artisan::output())->toContain('Made 1 report runs.')
        ->and($this->asRole('gms_worker', null, fn () => (int) DB::scalar('SELECT analytics.build_reports()')))->toBe(0);
});
