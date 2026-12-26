<?php

use App\Domain\Cases\CaseAction;
use App\Filament\Pages\CasePage;
use App\Filament\Pages\MyWorkPage;
use App\Filament\Pages\QueuesPage;
use App\Filament\Pages\SearchPage;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C05 case page, part a: the overview (issue #458), over
| ShowCaseOverview and ListCaseClocks (#396). Fixtures by the test
| superuser; the site itself as gms_staff, so RLS and the exclusion set
| apply. Synthetic staff, offices and cases only.
*/

/** A staff member who can sign in, with one role in force in $office. */
function cwpStaff(string $email, string $role, string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-cwp';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, 'office', ?, ?, ?)",
        [$user->id, $role, $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$user->id, $office]);

    return $user->refresh();
}

/** A case of $office filed $daysAgo days ago, in $state since a day later, accepted by $officer if given. */
function cwpCase(string $reference, string $state, int $daysAgo, string $office, ?StaffUser $officer = null): string
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    $id = (string) DB::scalar(
        'INSERT INTO cases.cases (reference, lead_office_id, created_at, state_changed_at)
         VALUES (?, ?, now() - make_interval(days => ?), now() - make_interval(days => ?)) RETURNING id',
        [$reference, $office, $daysAgo, $daysAgo],
    );
    DB::update('UPDATE cases.cases SET state = ?, state_changed_at = now() - make_interval(days => ?) WHERE id = ?', [$state, $daysAgo - 1, $id]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    DB::update('UPDATE cases.assignments SET ended_at = clock_timestamp() WHERE case_id = ? AND ended_at IS NULL', [$id]);
    DB::insert(
        'INSERT INTO cases.assignments (case_id, office_id, officer_id, accepted_at) VALUES (?, ?, ?, CASE WHEN ? THEN clock_timestamp() END)',
        [$id, $office, $officer?->id, $officer !== null],
    );

    return $id;
}

/** A time of the case as the page shows it, in Addis Ababa. */
function cwpTime(string $sql, array $bindings): string
{
    return (string) DB::scalar("SELECT to_char(($sql) AT TIME ZONE 'Africa/Addis_Ababa', 'YYYY-MM-DD HH24:MI')", $bindings);
}

/** A time from the database as the case overview shows it: both calendars (i18n.md §6.1). */
function cwpBoth(string $sql, array $bindings): string
{
    return MyWorkPage::bothCalendars((string) DB::scalar("SELECT ($sql)::text", $bindings));
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Cwp');
    $this->approver = $this->staff('Approver Cwp');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CWP-A', 'Synthetic Office Cwp') RETURNING id");
    $this->otherOffice = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CWP-B', 'Synthetic Office Cwp B') RETURNING id");
    $this->officer = cwpStaff('officer.cwp@gms.invalid', 'case_officer', $this->office);
    $this->auditor = cwpStaff('auditor.cwp@gms.invalid', 'auditor', $this->office);

    $this->case = cwpCase('GMS-2019-458001', 'investigation', 18, $this->office, $this->officer);
    DB::update('UPDATE cases.cases SET is_urgent = true, escalation_level = 1 WHERE id = ?', [$this->case]);
    $this->elsewhere = cwpCase('GMS-2019-458009', 'investigation', 3, $this->otherOffice);
    $this->times = [
        'since' => cwpBoth('SELECT state_changed_at FROM cases.cases WHERE id = ?', [$this->case]),
        'filed' => cwpBoth('SELECT created_at FROM cases.cases WHERE id = ?', [$this->case]),
        'accepted' => cwpBoth('SELECT accepted_at FROM cases.assignments WHERE case_id = ? AND ended_at IS NULL', [$this->case]),
        'started' => cwpTime("SELECT started_at FROM sla.case_clocks WHERE case_id = ? AND kind = 'resolution' AND stopped_at IS NULL", [$this->case]),
        'first_due' => cwpTime("SELECT original_due_at FROM sla.case_clocks WHERE case_id = ? AND kind = 'resolution' AND stopped_at IS NULL", [$this->case]),
        'due' => cwpTime("SELECT sla.clock_due_at(k, now()) FROM sla.case_clocks k WHERE case_id = ? AND kind = 'resolution' AND stopped_at IS NULL", [$this->case]),
    ];
    $this->used = (string) DB::scalar(
        "SELECT to_char(round(sla.clock_used_pct(k, now()), 1), 'FM9990.0') || '%' FROM sla.case_clocks k WHERE case_id = ? AND kind = 'resolution' AND stopped_at IS NULL",
        [$this->case],
    );

    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('is for every case role, not for an auditor', function () {
    $who = fn (StaffUser $user): bool => (function () use ($user): bool {
        $this->actingAs($user);

        return CasePage::canAccess();
    })->call($this);

    expect([$who($this->officer), $who($this->auditor)])->toBe([true, false])
        ->and(CasePage::urlFor($this->case))->toEndWith('/cases/'.$this->case)
        ->and(CasePage::shouldRegisterNavigation())->toBeFalse();
});

it('serves a case the officer may see', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->officer)->get('/cases/'.$this->case)
        ->assertOk()
        ->assertSee('Case GMS-2019-458001')
        ->assertSee('Synthetic Office Cwp');
});

it('refuses the page over HTTP to an auditor', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->auditor)->get('/cases/'.$this->case)->assertForbidden();
});

it('answers 404 for a case out of the officer\'s scope, saying nothing about it', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->officer)->get('/cases/'.$this->elsewhere)->assertNotFound()->assertDontSee('GMS-2019-458009');
});

it('answers 404 for a case that does not exist', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->officer)->get('/cases/00000000-0000-7000-8000-000000458999')->assertNotFound();
});

it('answers 404 for an address that is not a case id', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->officer)->get('/cases/GMS-2019-458001')->assertNotFound();
});

it('shows where the case is, who has it, how it was filed and what to see first', function () {
    $this->actingAs($this->officer);

    $page = Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSeeInOrder(['Where the case is', 'Investigation', 'What to see first', 'Who has it', 'How it was filed', 'SLA clocks'])
        ->assertDontSee('Merged into')
        ->assertDontSee('Closed because');

    expect($page->instance()->overview())->toMatchArray([
        'reference' => 'GMS-2019-458001',
        'state' => 'Investigation',
        'since' => $this->times['since'],
        'closure_reason' => null,
        'merged_into' => null,
        'merged_elsewhere' => false,
        'filed_at' => $this->times['filed'],
        'lead_office' => 'Synthetic Office Cwp',
        'officer' => 'Staff officer.cwp@gms.invalid',
        'accepted_at' => $this->times['accepted'],
        'urgent' => true,
        'level' => 'L1',
        'sensitivity' => 'Normal',
        'transfers' => 0,
        'appeals' => 0,
        'consent_missing' => false,
        'duplicate_suspected' => false,
    ])->and($page->instance()->getTitle())->toBe('Case GMS-2019-458001');
});

it('shows the case\'s SLA clocks, with the due time now and the share used', function () {
    $this->actingAs($this->officer);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSeeInOrder(['SLA clocks', 'Resolution', $this->times['started'], $this->times['first_due'], $this->times['due'], $this->used, 'Running']);
});

it('lists every clock with its words, times and status', function () {
    DB::statement('RESET ROLE');
    DB::update("UPDATE sla.case_clocks SET extension_days = 5 WHERE case_id = ? AND kind = 'resolution' AND stopped_at IS NULL", [$this->case]);
    DB::insert(
        "INSERT INTO sla.case_clocks (case_id, kind, generation, policy_version_id, started_at, original_due_at, due_at, stopped_at, met_original)
         SELECT case_id, 'first_response', 1, policy_version_id, started_at, started_at + interval '3 days', started_at + interval '3 days', started_at + interval '1 day', true
         FROM sla.case_clocks WHERE case_id = ? AND kind = 'resolution'",
        [$this->case],
    );
    $expected = array_map(fn (object $clock): array => [
        'kind' => ['first_response' => 'First response', 'resolution' => 'Resolution', 'appeal' => 'Appeal'][$clock->kind],
        'started' => $clock->started,
        'first_due' => $clock->first_due,
        'due' => $clock->due,
        'extension_days' => $clock->extension_days,
        'used' => $clock->used,
        'status' => $clock->status,
        'running_resolution' => $clock->kind === 'resolution' && $clock->status === 'Running',
    ], DB::select(
        "SELECT k.kind, to_char(k.started_at AT TIME ZONE 'Africa/Addis_Ababa', 'YYYY-MM-DD HH24:MI') AS started,
                to_char(k.original_due_at AT TIME ZONE 'Africa/Addis_Ababa', 'YYYY-MM-DD HH24:MI') AS first_due,
                to_char(CASE WHEN k.stopped_at IS NULL THEN sla.clock_due_at(k, now()) ELSE k.due_at END AT TIME ZONE 'Africa/Addis_Ababa', 'YYYY-MM-DD HH24:MI') AS due,
                k.extension_days,
                CASE WHEN k.stopped_at IS NULL THEN to_char(round(sla.clock_used_pct(k, now()), 1), 'FM9990.0') || '%' END AS used,
                CASE WHEN k.stopped_at IS NULL THEN 'Running' WHEN k.met_original THEN 'Stopped, on time' ELSE 'Stopped, late' END AS status
         FROM sla.case_clocks k WHERE k.case_id = ? ORDER BY k.started_at, k.generation, k.kind",
        [$this->case],
    ));
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->officer);

    $clocks = Livewire::test(CasePage::class, ['case' => $this->case])->instance()->clocks();

    expect($clocks)->toBe($expected)
        ->and(array_column($clocks, 'status'))->toContain('Running')
        ->and(array_column($clocks, 'status'))->toContain('Stopped, on time')
        ->and(array_column($clocks, 'due'))->not->toBe(array_column($clocks, 'first_due'));
});

it('links to the case a merged case went into', function () {
    (function () {
        DB::statement('RESET ROLE');
        $this->merged = cwpCase('GMS-2019-458002', 'investigation', 5, $this->office, $this->officer);
        DB::select("SELECT set_config('app.in_transition', 'on', true)");
        DB::update("UPDATE cases.cases SET state = 'closed', closure_reason = 'merged', primary_case_id = ?, closed_at = now() WHERE id = ?", [$this->case, $this->merged]);
        DB::select("SELECT set_config('app.in_transition', 'off', true)");
        DB::statement('SET ROLE gms_staff');
    })->call($this);
    $this->actingAs($this->officer);

    Livewire::test(CasePage::class, ['case' => $this->merged])
        ->assertSee('Closed because')
        ->assertSee('Merged')
        ->assertSee(CasePage::urlFor($this->case), false)
        ->assertSee('Open the case it was merged into');

    expect(Livewire::test(CasePage::class, ['case' => $this->merged])->instance()->overview())
        ->toMatchArray(['state' => 'Closed', 'closure_reason' => 'Merged', 'merged_into' => $this->case]);
});

it('opens the case from My work, the queues and search', function () {
    $this->actingAs($this->officer);
    $url = CasePage::urlFor($this->case);

    $work = Livewire::test(MyWorkPage::class);
    $rows = [...$work->instance()->work()['interim'], ...$work->instance()->work()['clocks'], ...$work->instance()->work()['escalations']];
    expect(substr_count($work->html(), 'href="'.$url.'"'))->toBe(count(array_filter($rows, fn (array $row): bool => $row['url'] === $url)))
        ->and(count(array_filter($rows, fn (array $row): bool => $row['url'] === $url)))->toBeGreaterThanOrEqual(1);
    $queue = Livewire::test(QueuesPage::class);
    $search = Livewire::test(SearchPage::class)->searchTable('GMS-2019-458001');

    expect($queue->instance()->getTable()->getRecordUrl($queue->instance()->getTableRecord($this->case)))->toBe($url)
        ->and($search->instance()->getTable()->getRecordUrl($search->instance()->getTableRecord($this->case)))->toBe($url);
});

it('names whether a clock runs, is paused, or stopped on time or late', function () {
    expect([
        CasePage::status(false, false, null),
        CasePage::status(true, false, null),
        CasePage::status(false, true, true),
        CasePage::status(false, true, false),
        CasePage::status(true, true, null),
    ])->toBe(['Running', 'Paused', 'Stopped, on time', 'Stopped, late', 'Stopped']);
});

it('keeps the simple state changes solid and outlines every other header action', function () {
    $this->actingAs($this->officer);

    $page = Livewire::test(CasePage::class, ['case' => $this->case])->instance();

    expect($page->getAction(CaseAction::AcceptCase->value)?->isOutlined())->toBeFalse()
        ->and($page->getAction('request_information')?->isOutlined())->toBeTrue();
});
