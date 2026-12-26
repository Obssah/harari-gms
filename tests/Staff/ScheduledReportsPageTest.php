<?php

use App\Actions\Analytics\DownloadReport;
use App\Actions\Analytics\RefreshCaseFacts;
use App\Actions\Analytics\ScheduledReports;
use App\Filament\Pages\ScheduledReportsPage;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use App\Support\Calendar\EthiopianCalendar;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C19 scheduled reports page (issue #556; issue #313; Q117), for the
| President's Office viewer and an office head. Synthetic staff and
| offices; the worker's build is called as the test superuser an hour
| ahead, so it makes last month's reports; the site as gms_staff.
*/

/** A staff member who can sign in, with $role across the region, or in $office, in force since 2020. */
function srsStaff(string $email, string $role, ?string $office = null): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-srs';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by, valid_from) VALUES (?, ?, ?, ?, ?, ?, ?)',
        [$user->id, $role, $office === null ? 'region' : 'office', $office, test()->granter, test()->approver, '2020-01-01 00:00:00+00'],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$user->id, $office]);

    return $user->refresh();
}

/** Runs $callback as gms_staff, as the staff site does. */
function srsAsStaff(Closure $callback): mixed
{
    DB::statement('SET ROLE gms_staff');
    try {
        return $callback();
    } finally {
        DB::statement('RESET ROLE');
    }
}

/** The worker's build an hour from now, as the superuser; returns the runs made. */
function srsBuild(): int
{
    app(RefreshCaseFacts::class)->handle();

    return (int) DB::scalar("SELECT analytics.build_reports_at(now() + interval '1 hour')");
}

/** A private method of the page, called on its instance. */
function srsCall(object $page, string $method, mixed ...$arguments): mixed
{
    return (fn (): mixed => $this->{$method}(...$arguments))->call($page);
}

/** @return list<string> the notices sent since the last call, title and body */
function srsNotices(): array
{
    app(NotificationMailbox::class)->flush();
    $centre = new Notifications;
    $centre->mount();
    $centre->pullNotifications();

    return $centre->notifications->map(fn (Notification $n): string => trim($n->getTitle().' '.$n->getBody()))->values()->all();
}

/** What the page shows for a time: Addis Ababa, to the minute. */
function srsTime(string $at): string
{
    return CarbonImmutable::parse($at)->setTimezone(EthiopianCalendar::timezone())->format('Y-m-d H:i');
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Srs');
    $this->approver = $this->staff('Approver Srs');
    DB::statement('DELETE FROM directory.offices');
    $this->officeA = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-SRS-A', 'Synthetic Office Srs A') RETURNING id");
    $this->officeB = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-SRS-B', 'Synthetic Office Srs B') RETURNING id");
    $this->officeC = (string) DB::scalar("INSERT INTO directory.offices (code, name, active) VALUES ('OFF-SRS-C', 'Synthetic Office Srs C', false) RETURNING id");
    $this->viewer = srsStaff('viewer.srs@gms.invalid', 'president_office_viewer');
    $this->viewer2 = srsStaff('viewer2.srs@gms.invalid', 'president_office_viewer');
    $this->headA = srsStaff('head-a.srs@gms.invalid', 'office_head', $this->officeA);
    $this->headB = srsStaff('head-b.srs@gms.invalid', 'office_head', $this->officeB);
    $this->officer = srsStaff('officer.srs@gms.invalid', 'case_officer', $this->officeA);

    Filament::setCurrentPanel(Filament::getPanel('staff'));
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('is for the President\'s Office viewer and an office head only', function () {
    DB::statement('SET ROLE gms_staff');
    $who = fn (StaffUser $user): bool => (function () use ($user): bool {
        $this->actingAs($user);

        return ScheduledReportsPage::canAccess();
    })->call($this);

    expect(ScheduledReportsPage::canAccess())->toBeFalse()
        ->and([$who($this->viewer), $who($this->headA), $who($this->officer)])->toBe([true, true, false])
        ->and(ScheduledReportsPage::getNavigationLabel())->toBe('Reports');

    StaffSession::start(session()->driver());
    $this->actingAs($this->viewer)->get('/reports')->assertOk()
        ->assertSee('Scheduled reports')->assertSee('You have not scheduled a report.')
        ->assertSee('No report yet.')->assertSee('A report is made early each month for the month before.');
});

it('refuses the page over HTTP to a case officer', function () {
    DB::statement('SET ROLE gms_staff');
    StaffSession::start(session()->driver());

    $this->actingAs($this->officer)->get('/reports')->assertForbidden();
});

it('offers the viewer the region and every active office, and a head their own office', function () {
    DB::statement('SET ROLE gms_staff');

    expect(app(ScheduledReports::class)->scopes($this->viewer))
        ->toBe(['region' => true, 'offices' => [$this->officeA => 'Synthetic Office Srs A', $this->officeB => 'Synthetic Office Srs B']])
        ->and(app(ScheduledReports::class)->scopes($this->headA))->toBe(['region' => false, 'offices' => [$this->officeA => 'Synthetic Office Srs A']])
        ->and(app(ScheduledReports::class)->scopes($this->officer))->toBe(['region' => false, 'offices' => []]);

    // A viewer for one office only, a head of an inactive office, and a viewer whose role has ended.
    DB::statement('RESET ROLE');
    $officeViewer = srsStaff('office-viewer.srs@gms.invalid', 'president_office_viewer', $this->officeA);
    $headC = srsStaff('head-c.srs@gms.invalid', 'office_head', $this->officeC);
    DB::update("UPDATE access.role_assignments SET valid_to = now() - interval '1 day' WHERE staff_user_id = ?", [$this->viewer2->id]);
    DB::statement('SET ROLE gms_staff');
    expect(app(ScheduledReports::class)->scopes($officeViewer))->toBe(['region' => false, 'offices' => []])
        ->and(app(ScheduledReports::class)->scopes($headC))->toBe(['region' => false, 'offices' => []])
        ->and(app(ScheduledReports::class)->scopes($this->viewer2))->toBe(['region' => false, 'offices' => []]);
    $this->actingAs($headC);
    Livewire::test(ScheduledReportsPage::class)->assertActionHidden('schedule_report');

    $this->actingAs($this->viewer);
    $page = Livewire::test(ScheduledReportsPage::class);
    expect(srsCall($page->instance(), 'scopeOptions'))->toBe([
        'region' => 'The whole region', $this->officeA => 'Synthetic Office Srs A', $this->officeB => 'Synthetic Office Srs B',
    ]);
    $page->assertActionVisible('schedule_report')
        ->assertActionHidden('change_schedule')->assertActionHidden('add_recipient')->assertActionHidden('remove_recipient')
        ->assertActionHidden('stop_schedule')->assertActionHidden('download_report');

    $this->actingAs($this->headA);
    $head = Livewire::test(ScheduledReportsPage::class);
    expect(srsCall($head->instance(), 'scopeOptions'))->toBe([$this->officeA => 'Synthetic Office Srs A']);
    $head->callAction('schedule_report', data: ['scope' => $this->officeB, 'locale' => 'en', 'formats' => ['pdf']])
        ->assertHasActionErrors(['scope' => 'in']);
    expect(app(ScheduledReports::class)->schedules($this->headA))->toBe([]);
});

it('schedules a report, and says why when it cannot', function () {
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->viewer);

    Livewire::test(ScheduledReportsPage::class)
        ->assertSee('You have not scheduled a report.')
        ->callAction('schedule_report', data: ['scope' => 'region', 'locale' => 'am', 'formats' => ['pdf', 'docx']])
        ->assertHasNoActionErrors()->assertSeeInOrder(['Office scorecards: The whole region', 'Amharic', 'DOCX (Word), PDF'])->assertDontSee('You have not scheduled a report.');
    expect(srsNotices())->toBe(['Saved']);
    Livewire::test(ScheduledReportsPage::class)
        ->callAction('schedule_report', data: ['scope' => $this->officeA, 'locale' => 'har', 'formats' => ['docx']]);
    expect(srsNotices())->toBe(['Saved']);

    $mine = app(ScheduledReports::class)->schedules($this->viewer);
    expect(array_map(fn (array $s): array => [$s['office_id'], $s['locale'], $s['formats']], $mine))
        ->toEqualCanonicalizing([[null, 'am', ['docx', 'pdf']], [$this->officeA, 'har', ['docx']]]);
    $region = $mine[0]['office_id'] === null ? $mine[0] : $mine[1];

    $page = Livewire::test(ScheduledReportsPage::class);
    $shown = array_column($page->instance()->schedules(), null, 'id');
    expect($shown[$region['id']])->toBe([
        'id' => $region['id'], 'scope' => 'The whole region', 'language' => 'Amharic', 'formats' => 'DOCX (Word), PDF',
        'recipients' => 'Sent to you only', 'since' => srsTime($region['created_at']), 'stopped' => null,
    ])
        ->and(srsCall($page->instance(), 'liveSchedules'))->toEqualCanonicalizing([
            $region['id'] => 'The whole region, in Amharic',
            $mine[$mine[0] === $region ? 1 : 0]['id'] => 'Synthetic Office Srs A, in Harari',
        ]);
    $page->assertSee('Your schedules')->assertSeeInOrder(['Office scorecards: The whole region', 'Amharic', 'DOCX (Word), PDF'])
        ->assertSee('Sent to you only')->assertSee('Since '.srsTime($region['created_at']))
        ->assertActionVisible('change_schedule')->assertActionVisible('add_recipient')->assertActionHidden('remove_recipient');

    Livewire::test(ScheduledReportsPage::class)
        ->callAction('schedule_report', data: ['scope' => 'region', 'locale' => 'en', 'formats' => ['pdf']]);
    expect(srsNotices())->toBe(['Not changed You already have a live report for this scope; change it instead.']);
    Livewire::test(ScheduledReportsPage::class)
        ->callAction('schedule_report', data: ['scope' => 'region', 'locale' => 'en', 'formats' => []])
        ->assertHasActionErrors(['formats' => 'required']);
    expect(app(ScheduledReports::class)->schedules($this->viewer))->toHaveCount(2);
});

it('changes a schedule, keeps its distribution list, and stops it', function () {
    $id = srsAsStaff(fn (): string => app(ScheduledReports::class)->schedule($this->viewer, null, 'en', ['pdf']));
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->viewer);

    Livewire::test(ScheduledReportsPage::class)
        ->callAction('change_schedule', data: ['schedule' => $id, 'locale' => 'om', 'formats' => ['docx']])
        ->assertSeeInOrder(['Office scorecards: The whole region', 'Afaan Oromoo', 'DOCX (Word)']);
    expect(srsNotices())->toBe(['Saved']);
    Livewire::test(ScheduledReportsPage::class)
        ->callAction('change_schedule', data: ['schedule' => $id, 'locale' => 'om', 'formats' => ['docx']]);
    expect(srsNotices())->toBe(['Not changed Give a new language or new formats.']);

    // Add by email, in any letter case; a stranger, someone who cannot read the scope, the owner, twice.
    $add = fn (string $email) => Livewire::test(ScheduledReportsPage::class)
        ->callAction('add_recipient', data: ['schedule' => $id, 'email' => $email]);
    $add('VIEWER2.srs@gms.invalid');
    expect(srsNotices())->toBe(['Saved']);
    $add('nobody.srs@gms.invalid');
    expect(srsNotices())->toBe(['Not changed No staff account has that email.']);
    $add('head-a.srs@gms.invalid');
    expect(srsNotices())->toBe(['Not changed A recipient must be able to read the report\'s scope themselves.']);
    $add('viewer.srs@gms.invalid');
    expect(srsNotices())->toBe(['Not changed The owner always receives the report.']);
    $add('viewer2.srs@gms.invalid');
    expect(srsNotices())->toBe(['Not changed That person is already on the distribution list.']);

    $page = Livewire::test(ScheduledReportsPage::class);
    expect($page->instance()->schedules()[0])->toMatchArray([
        'language' => 'Afaan Oromoo', 'formats' => 'DOCX (Word)', 'recipients' => 'Sent to you and Staff viewer2.srs@gms.invalid',
    ])
        ->and(srsCall($page->instance(), 'recipients', $id))->toBe([$this->viewer2->id => 'Staff viewer2.srs@gms.invalid'])
        ->and(srsCall($page->instance(), 'recipients', null))->toBe([$this->viewer2->id => 'Staff viewer2.srs@gms.invalid'])
        ->and(srsCall($page->instance(), 'recipients', 'another'))->toBe([]);
    $page->assertActionVisible('remove_recipient')->assertSee('Sent to you and Staff viewer2.srs@gms.invalid');

    Livewire::test(ScheduledReportsPage::class)
        ->callAction('remove_recipient', data: ['schedule' => $id, 'recipient' => $this->viewer->id])
        ->assertHasActionErrors(['recipient' => 'in']);
    Livewire::test(ScheduledReportsPage::class)
        ->callAction('remove_recipient', data: ['schedule' => $id, 'recipient' => $this->viewer2->id]);
    expect(srsNotices())->toBe(['Saved']);
    expect(app(ScheduledReports::class)->schedules($this->viewer)[0]['recipients'])->toBe([]);

    srsAsStaff(fn () => app(ScheduledReports::class)->addRecipient($this->viewer, $id, $this->viewer2->id));
    DB::statement('SET ROLE gms_staff');
    Livewire::test(ScheduledReportsPage::class)
        ->callAction('stop_schedule', data: ['schedule' => $id]);
    expect(srsNotices())->toBe(['Saved']);

    $stopped = app(ScheduledReports::class)->schedules($this->viewer)[0];
    $page = Livewire::test(ScheduledReportsPage::class);
    expect($stopped['stopped_at'])->not->toBeNull()
        ->and($page->instance()->schedules()[0]['stopped'])->toBe(srsTime((string) $stopped['stopped_at']))
        ->and(srsCall($page->instance(), 'liveSchedules'))->toBe([])
        ->and(srsCall($page->instance(), 'recipients', null))->toBe([])
        ->and(srsCall($page->instance(), 'recipients', $id))->toBe([]);
    $page->assertActionHidden('remove_recipient')->assertSee('Since '.srsTime($stopped['created_at']).'; stopped '.srsTime((string) $stopped['stopped_at']))
        ->assertActionHidden('change_schedule')->assertActionHidden('add_recipient')->assertActionHidden('stop_schedule');
});

it('lists the reports the person reads, and gives each in the files it was scheduled in', function () {
    $region = srsAsStaff(fn (): string => app(ScheduledReports::class)->schedule($this->viewer, null, 'en', ['pdf']));
    $office = srsAsStaff(fn (): string => app(ScheduledReports::class)->schedule($this->headA, $this->officeA, 'am', ['pdf', 'docx']));
    srsAsStaff(fn () => app(ScheduledReports::class)->addRecipient($this->headA, $office, $this->viewer->id));
    expect(srsBuild())->toBe(2);

    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->viewer);
    $reports = app(ScheduledReports::class)->reports($this->viewer);
    $ids = array_column($reports, 'id', 'schedule_id');
    $month = CarbonImmutable::parse($reports[0]['month'])->format('F Y');

    $page = Livewire::test(ScheduledReportsPage::class);
    $records = $page->instance()->reportRecords();
    expect(array_keys($records))->toEqualCanonicalizing(array_values($ids))
        ->and($records[$ids[$region]])->toMatchArray([
            'month_name' => $month, 'scope' => 'The whole region', 'language' => 'English', 'format_names' => 'PDF',
            'state' => 'Ready', 'built' => srsTime($reports[0]['built_at']), 'whose' => 'Yours',
        ])
        ->and($records[$ids[$office]])->toMatchArray([
            'scope' => 'Synthetic Office Srs A', 'language' => 'Amharic', 'format_names' => 'DOCX (Word), PDF', 'whose' => 'Sent to you',
        ])
        ->and(srsCall($page->instance(), 'builtReports'))->toEqualCanonicalizing([
            $ids[$region] => "{$month}, The whole region", $ids[$office] => "{$month}, Synthetic Office Srs A",
        ])
        ->and(srsCall($page->instance(), 'reportFormats', $ids[$region]))->toBe(['pdf' => 'PDF'])
        ->and(srsCall($page->instance(), 'reportFormats', $ids[$office]))->toBe(['pdf' => 'PDF', 'docx' => 'DOCX (Word)'])
        ->and(srsCall($page->instance(), 'reportFormats', null))->toBe([]);

    $table = $page->instance()->getTable();
    expect(array_map(fn (string $column): mixed => $table->getColumn($column)?->getLabel(), ['month_name', 'scope', 'language', 'format_names', 'state', 'built', 'whose']))
        ->toBe(['Month', 'For', 'Language', 'Files', 'Status', 'Made', 'Whose']);
    $page->assertSee($month)->assertSee('Synthetic Office Srs A')->assertSee('Sent to you')->assertSee('Ready')
        ->assertActionVisible('download_report');

    $file = app(DownloadReport::class)->handle($this->viewer, $ids[$region], 'pdf');
    Livewire::test(ScheduledReportsPage::class)
        ->callAction('download_report', data: ['report' => $ids[$region], 'format' => 'pdf'])
        ->assertHasNoActionErrors()->assertFileDownloaded($file['filename']);
    Livewire::test(ScheduledReportsPage::class)
        ->callAction('download_report', data: ['report' => $ids[$region], 'format' => 'docx'])
        ->assertHasActionErrors(['format' => 'in'])->assertNoFileDownloaded();

    // The office head's own copy is theirs; the other head reads nothing.
    $this->actingAs($this->headA);
    expect(array_column(Livewire::test(ScheduledReportsPage::class)->instance()->reportRecords(), 'whose'))->toBe(['Yours']);
    $this->actingAs($this->headB);
    expect(Livewire::test(ScheduledReportsPage::class)->instance()->reportRecords())->toBe([]);
});

it('shows a report not built when the owner had no role for it, and does not offer it', function () {
    srsAsStaff(fn (): string => app(ScheduledReports::class)->schedule($this->headA, $this->officeA, 'en', ['pdf']));
    DB::update("UPDATE access.role_assignments SET valid_to = now() + interval '30 minutes' WHERE staff_user_id = ?", [$this->headA->id]);
    srsBuild();

    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->headA);
    $page = Livewire::test(ScheduledReportsPage::class);

    expect(array_column($page->instance()->reportRecords(), 'state'))->toBe(['Not built: you no longer held a role for it'])
        ->and(srsCall($page->instance(), 'builtReports'))->toBe([]);
    $page->assertActionHidden('download_report')->assertSee('Not built: you no longer held a role for it');
});

it('says so when a report cannot be opened any more', function () {
    $region = srsAsStaff(fn (): string => app(ScheduledReports::class)->schedule($this->viewer, null, 'en', ['pdf']));
    srsAsStaff(fn () => app(ScheduledReports::class)->addRecipient($this->viewer, $region, $this->viewer2->id));
    srsBuild();

    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->viewer2);
    $page = Livewire::test(ScheduledReportsPage::class);
    $id = array_key_first($page->instance()->reportRecords());

    // Taken off the list after the page opened: the download is gone, and one in flight is refused.
    DB::statement('RESET ROLE');
    DB::delete('DELETE FROM analytics.report_recipients WHERE staff_user_id = ?', [$this->viewer2->id]);
    DB::statement('SET ROLE gms_staff');

    $page->callAction('download_report', data: ['report' => $id, 'format' => 'pdf'])->assertNoFileDownloaded();
    expect(srsNotices())->toBe([]);
    Livewire::test(ScheduledReportsPage::class)->assertActionHidden('download_report');
    expect(fn () => srsCall($page->instance(), 'download', Action::make('download_report'), (string) $id, 'pdf'))->toThrow(Halt::class);
    expect(srsNotices())->toBe(['Not opened No report has that id.']);
    expect(fn () => srsCall($page->instance(), 'download', Action::make('download_report'), (string) $id, 'odt'))->toThrow(Halt::class);
    expect(srsNotices())->toBe(['Not opened A report file is a PDF or a DOCX.']);
});

it('lists the schedules as a table with their language, format and last run (screen C19, issue #1219)', function () {
    $region = srsAsStaff(fn (): string => app(ScheduledReports::class)->schedule($this->viewer, null, 'en', ['pdf']));
    expect(srsBuild())->toBe(1);
    $later = srsAsStaff(fn (): string => app(ScheduledReports::class)->schedule($this->viewer, $this->officeA, 'om', ['docx']));

    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->viewer);
    $built = app(ScheduledReports::class)->reports($this->viewer)[0]['built_at'];

    $page = Livewire::test(ScheduledReportsPage::class);
    expect($page->instance()->lastRun($region))->toBe(srsTime($built))
        ->and($page->instance()->lastRun($later))->toBeNull()
        ->and($page->instance()->lastRun('another'))->toBeNull();
    $page->assertSeeInOrder(['Report', 'Schedule', 'Language', 'Format', 'Sent to', 'Last run'])
        ->assertSeeInOrder(['Office scorecards: The whole region', 'Early each month, for the month before', 'English', 'PDF', 'Sent to you only', srsTime($built)])
        ->assertSeeInOrder(['Office scorecards: Synthetic Office Srs A', 'Afaan Oromoo', 'DOCX (Word)', 'Not yet']);
});
