<?php

use App\Actions\Analytics\RefreshCaseFacts;
use App\Filament\Pages\OfficeScorecardsPage;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use App\Support\Calendar\EthiopianCalendar;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C18 office scorecards page (issue #554; issue #311; Q116), for the
| President's Office viewer and an office head. Synthetic cases written
| straight into the tables by the test superuser with the triggers off,
| filed last month; the facts rebuilt; then the site as gms_staff.
*/

/** A staff member who can sign in, with $role across the region, or in $office. */
function ospStaff(string $email, string $role, ?string $office = null): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-osp';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$user->id, $role, $office === null ? 'region' : 'office', $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$user->id, $office]);

    return $user->refresh();
}

/** The first day of the month $back months ago, Addis Ababa time. */
function ospMonth(int $back = 1): CarbonImmutable
{
    return CarbonImmutable::now(EthiopianCalendar::timezone())->startOfMonth()->subMonths($back);
}

/** A case at office A filed on the third of last month; closed in 10 days, on time or not, when $closed. */
function ospCase(bool $closed = false, bool $onTime = true): string
{
    static $n = 0;
    $n++;
    $filed = ospMonth()->addDays(2)->setTime(9, 0);
    $columns = [
        'reference' => sprintf('GMS-2019-%06d', 554000 + $n),
        'created_at' => $filed->toIso8601String(),
        'state' => $closed ? 'closed' : 'registered',
        'channel' => 'web',
        'lead_office_id' => test()->officeA,
    ];
    if ($closed) {
        $columns += ['closed_at' => $filed->addDays(10)->toIso8601String(), 'closure_reason' => 'resolved'];
    }

    DB::statement('SET LOCAL session_replication_role = replica');
    $id = (string) DB::scalar(
        'INSERT INTO cases.cases ('.implode(', ', array_keys($columns)).') VALUES ('.implode(', ', array_fill(0, count($columns), '?')).') RETURNING id',
        array_values($columns),
    );
    if ($closed) {
        DB::insert(
            "INSERT INTO sla.case_clocks (case_id, kind, generation, policy_version_id, started_at, original_due_at, due_at, stopped_at, met_original)
             VALUES (?, 'resolution', 1, gen_random_uuid(), ?, ?, ?, ?, ?)",
            [$id, $columns['created_at'], $columns['closed_at'], $columns['closed_at'], $columns['closed_at'], $onTime],
        );
    }
    DB::statement('SET LOCAL session_replication_role = origin');

    return $id;
}

/** An appeal on $case, upheld, dismissed or not yet decided. */
function ospAppeal(string $case, ?string $decision): void
{
    DB::statement('SET LOCAL session_replication_role = replica');
    DB::update('UPDATE cases.cases SET appeal_count = 1 WHERE id = ?', [$case]);
    DB::insert(
        "INSERT INTO cases.appeals (case_id, grounds_code, appellate_officer_id, decision, decided_at) VALUES (?, 'unfair', ?, ?, CASE WHEN ?::text IS NULL THEN NULL ELSE now() END)",
        [$case, $decision === null ? null : test()->granter, $decision, $decision],
    );
    DB::statement('SET LOCAL session_replication_role = origin');
}

/** A corrective action at office A, due $due; closed as $status on $closedOn (Addis Ababa) when given. */
function ospAction(string $due, string $status = 'open', ?string $closedOn = null): void
{
    DB::insert(
        "INSERT INTO cases.corrective_actions (office_id, root_cause_code, title, details, owner_id, due_on, status, outcome, opened_by, closed_by, closed_at)
         VALUES (?, 'osp_cause', 'Synthetic: an action', 'Synthetic: what is to be done.', ?, ?::date, ?,
                 CASE WHEN ? = 'open' THEN NULL ELSE 'Synthetic: the outcome.' END, ?,
                 CASE WHEN ? = 'open' THEN NULL ELSE ?::uuid END,
                 (?::date + time '12:00') AT TIME ZONE 'Africa/Addis_Ababa')",
        [test()->officeA, test()->granter, $due, $status, $status, test()->granter, $status, test()->granter, $closedOn],
    );
}

/** The filters, as the table takes them: last month unless told otherwise. */
function ospShow(array $show = []): array
{
    return ['show' => [...['from' => ospMonth()->format('Y-m-d'), 'to' => ospMonth()->format('Y-m-d')], ...$show]];
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Osp');
    $this->approver = $this->staff('Approver Osp');
    DB::statement('DELETE FROM directory.offices');
    $this->officeA = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-OSP-A', 'Synthetic Office Osp A') RETURNING id");
    $this->officeB = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-OSP-B', 'Synthetic Office Osp B') RETURNING id");
    $this->officeC = (string) DB::scalar("INSERT INTO directory.offices (code, name, active) VALUES ('OFF-OSP-C', 'Synthetic Office Osp C', false) RETURNING id");
    DB::insert("INSERT INTO config.root_causes (code, kind, label) VALUES ('osp_cause', 'service', 'Synthetic: a cause')");
    $this->viewer = ospStaff('viewer.osp@gms.invalid', 'president_office_viewer');
    $this->head = ospStaff('head.osp@gms.invalid', 'office_head', $this->officeB);
    $this->officer = ospStaff('officer.osp@gms.invalid', 'case_officer', $this->officeA);

    // Six cases at office A filed last month: one still open, five closed,
    // four of them on time; ratings 4, 4, 3, 5 and 2; every case appealed,
    // two appeals upheld, three dismissed and one not decided yet.
    $cases = [ospCase()];
    foreach ([4, 4, 3, 5, 2] as $i => $score) {
        $cases[] = $id = ospCase(true, $i !== 0);
        DB::statement('SET LOCAL session_replication_role = replica');
        DB::insert('INSERT INTO cases.ratings (case_id, score) VALUES (?, ?)', [$id, $score]);
        DB::statement('SET LOCAL session_replication_role = origin');
    }
    foreach (['upheld', 'upheld', 'dismissed', 'dismissed', 'dismissed', null] as $i => $decision) {
        ospAppeal($cases[$i], $decision);
    }

    // Office A's corrective actions: two open (one overdue), three done in
    // last month (one late), one dropped in it, and one done the month before.
    $today = CarbonImmutable::now(EthiopianCalendar::timezone());
    $last = ospMonth();
    ospAction($today->addDays(5)->toDateString());
    ospAction($today->subDay()->toDateString());
    ospAction($last->addDays(20)->toDateString(), 'done', $last->addDays(10)->toDateString());
    ospAction($last->addDays(20)->toDateString(), 'done', $last->addDays(20)->toDateString());
    ospAction($last->addDays(5)->toDateString(), 'done', $last->addDays(10)->toDateString());
    ospAction($last->addDays(5)->toDateString(), 'dropped', $last->addDays(10)->toDateString());
    ospAction(ospMonth(2)->toDateString(), 'done', ospMonth(2)->addDays(3)->toDateString());

    Filament::setCurrentPanel(Filament::getPanel('staff'));
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('is for the President\'s Office viewer and an office head only', function () {
    DB::statement('SET ROLE gms_staff');
    $who = fn (StaffUser $user): bool => (function () use ($user): bool {
        $this->actingAs($user);

        return OfficeScorecardsPage::canAccess();
    })->call($this);

    expect(OfficeScorecardsPage::canAccess())->toBeFalse()
        ->and([$who($this->viewer), $who($this->head), $who($this->officer)])->toBe([true, true, false]);

    StaffSession::start(session()->driver());
    $this->actingAs($this->viewer)->get('/office-scorecards')->assertOk()
        ->assertSee('Office scorecards')->assertSee('A count under 5 is hidden')->assertSee('The figures have not been built yet.');
});

it('refuses the page over HTTP to a case officer', function () {
    DB::statement('SET ROLE gms_staff');
    StaffSession::start(session()->driver());

    $this->actingAs($this->officer)->get('/office-scorecards')->assertForbidden();
});

it('shows each office with its figures and corrective actions, hiding small numbers', function () {
    app(RefreshCaseFacts::class)->handle();
    $built = DB::scalar("SELECT to_char(built_at AT TIME ZONE 'Africa/Addis_Ababa', 'YYYY-MM-DD HH24:MI') FROM analytics.facts_built");
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->viewer);

    $page = Livewire::test(OfficeScorecardsPage::class);
    $offices = $page->instance()->offices(ospShow());

    expect(array_keys($offices))->toEqualCanonicalizing([$this->officeA, $this->officeB, $this->officeC])
        ->and($offices[$this->officeA])->toMatchArray([
            'name' => 'Synthetic Office Osp A', 'filed' => 6, 'still_open' => null,
            'on_time' => '80%', 'rating' => '3.6 / 5', 'appeals' => '100%', 'overturned' => '33%',
            'actions_open' => 2, 'actions_overdue' => 1, 'actions_done' => '3 (1 late)', 'actions_dropped' => 1,
        ])
        ->and($offices[$this->officeB])->toMatchArray([
            'name' => 'Synthetic Office Osp B', 'filed' => null, 'on_time' => null, 'rating' => null, 'appeals' => null, 'overturned' => null,
            'actions_open' => 0, 'actions_overdue' => 0, 'actions_done' => '0', 'actions_dropped' => 0,
        ])
        ->and($offices[$this->officeC]['name'])->toBe('Synthetic Office Osp C (no longer active)')
        ->and($page->instance()->builtAt)->toBe($built);

    $columns = ['name', 'filed', 'still_open', 'on_time', 'rating', 'appeals', 'overturned', 'actions_open', 'actions_overdue', 'actions_done', 'actions_dropped'];
    $table = $page->instance()->getTable();
    expect(array_map(fn (string $column): mixed => $table->getColumn($column)?->getLabel(), $columns))->toBe([
        'Office', 'Filed', 'Still open', 'On time', 'Mean rating', 'Appealed', 'Appeals upheld',
        'Corrective actions open', 'Overdue', 'Done in the period', 'Dropped in the period',
    ])
        ->and(array_map(fn (string $column): mixed => $table->getColumn($column)?->getPlaceholder(), array_slice($columns, 1, 6)))
        ->toBe(['Hidden', 'Hidden', 'Too few', 'Too few', 'Too few', 'Too few']);

    $page->filterTable('show', ospShow()['show'])
        ->assertSeeInOrder(['Synthetic Office Osp A', '6', 'Hidden', '80%', '3.6', '100%', '33%', '2', '1', '3 (1 late)', '1'])
        ->assertSee('Synthetic Office Osp C (no longer active)')
        ->assertSee("Figures as of {$built}.");

    // The month before: only the action done then counts.
    $before = $page->instance()->offices(ospShow(['from' => ospMonth(2)->format('Y-m-d'), 'to' => ospMonth(2)->format('Y-m-d')]));
    expect($before[$this->officeA])->toMatchArray(['filed' => null, 'actions_open' => 2, 'actions_done' => '1 (1 late)', 'actions_dropped' => 0]);
});

it('shows an office head only their offices', function () {
    app(RefreshCaseFacts::class)->handle();
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->head);

    $offices = Livewire::test(OfficeScorecardsPage::class)->instance()->offices(ospShow());

    expect(array_keys($offices))->toBe([$this->officeB]);
});

it('shows the last 3 months by default, and says why when the months cannot be used', function () {
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->viewer);
    $page = Livewire::test(OfficeScorecardsPage::class);
    $message = 'Choose a first month no later than the last, at most 12 months apart.';

    expect(OfficeScorecardsPage::defaultFrom())->toBe(ospMonth(2)->format('Y-m-d'))
        ->and(OfficeScorecardsPage::getNavigationLabel())->toBe('Office scorecards')
        ->and($page->instance()->offices(null)[$this->officeA]['actions_done'] ?? null)->toBe('4 (2 late)')
        ->and($page->instance()->offices(ospShow(['from' => '']))[$this->officeA]['actions_done'] ?? null)->toBe('4 (2 late)')
        ->and($page->instance()->problem)->toBeNull()
        ->and($page->instance()->offices(ospShow(['from' => ospMonth(0)->format('Y-m-d'), 'to' => ospMonth(1)->format('Y-m-d')])))->toBe([])
        ->and($page->instance()->problem)->toBe($message)
        ->and($page->instance()->offices(ospShow(['from' => ospMonth(13)->format('Y-m-d')])))->toBe([])
        ->and($page->instance()->problem)->toBe($message)
        ->and($page->instance()->offices(ospShow(['from' => ospMonth(12)->format('Y-m-d')])))->toHaveCount(3)
        ->and($page->instance()->problem)->toBeNull();

    expect($page->instance()->tableFilters['show'] ?? null)->toBe(['from' => ospMonth(2)->format('Y-m-d'), 'to' => ospMonth(0)->format('Y-m-d')]);

    $page->filterTable('show', ospShow(['from' => ospMonth(0)->format('Y-m-d'), 'to' => ospMonth(1)->format('Y-m-d')])['show'])
        ->assertSee($message);
});

it('says so when the person\'s role ended after the page opened', function () {
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->viewer);
    $page = Livewire::test(OfficeScorecardsPage::class);

    DB::statement('RESET ROLE');
    DB::update("UPDATE access.role_assignments SET valid_from = now() - interval '1 day', valid_to = now() - interval '1 minute' WHERE staff_user_id = ?", [$this->viewer->id]);
    DB::statement('SET ROLE gms_staff');

    expect($page->instance()->offices(ospShow()))->toBe([])
        ->and($page->instance()->problem)->toBe('Only the President\'s Office viewer or an office head reads the scorecards.');
});

it('shows a card per office with its rates as bars and no grade, above the table (screen C18, issue #1216)', function () {
    app(RefreshCaseFacts::class)->handle();
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->viewer);

    $page = Livewire::test(OfficeScorecardsPage::class);
    $cards = [];
    foreach ($page->instance()->cards(ospShow()) as $card) {
        $cards[$card['name']] = $card;
    }

    $a = $cards['Synthetic Office Osp A'];
    expect(array_keys($cards))->toEqualCanonicalizing(['Synthetic Office Osp A', 'Synthetic Office Osp B', 'Synthetic Office Osp C (no longer active)'])
        ->and([$a['filed'], $a['still_open'], $a['actions'], $a['actions_done'], $a['actions_all']])->toBe(['6', 'Hidden', '3 done of 5 · 1 overdue', 3, 5])
        ->and(array_map(fn (array $bar): array => [$bar['label'], $bar['value'], $bar['meter']['value'] ?? null], $a['bars']))->toBe([
            ['On time', '80%', 80.0], ['Mean rating', '3.6 / 5', 3.6], ['Appealed', '100%', 100.0], ['Appeals upheld', '33%', 33.3],
        ])
        ->and(array_map(fn (array $bar): mixed => $bar['meter'], $cards['Synthetic Office Osp B']['bars']))->toBe([null, null, null, null])
        ->and(array_column($cards['Synthetic Office Osp B']['bars'], 'value'))->toBe(['Too few', 'Too few', 'Too few', 'Too few'])
        ->and($cards['Synthetic Office Osp B']['actions_all'])->toBe(0);

    // The page opens on the last 3 months: last month's cases, and one more action done.
    $page->assertSeeHtml('class="console-score-cards"')
        ->assertSeeInOrder(['Synthetic Office Osp A', 'Filed: 6 · still open: Hidden', 'On time', '80%', '4 done of 6 · 1 overdue'])
        ->assertDontSee('Grade');
});

it('draws rates and ratings as bars with good marks for each (issue #1216)', function () {
    expect(OfficeScorecardsPage::rateBar('On time', 0.8, true))->toBe(['label' => 'On time', 'value' => '80%', 'meter' => ['value' => 80.0, 'min' => 0, 'max' => 100, 'low' => 70.0, 'high' => 85.0, 'optimum' => 100]])
        ->and(OfficeScorecardsPage::rateBar('Appealed', 0.06, false)['meter'])->toBe(['value' => 6.0, 'min' => 0, 'max' => 100, 'low' => 10.0, 'high' => 25.0, 'optimum' => 0])
        ->and(OfficeScorecardsPage::rateBar('Appealed', null, false))->toBe(['label' => 'Appealed', 'value' => 'Too few', 'meter' => null])
        ->and(OfficeScorecardsPage::ratingBar(3.64))->toBe(['label' => 'Mean rating', 'value' => '3.6 / 5', 'meter' => ['value' => 3.6, 'min' => 1, 'max' => 5, 'low' => 3.0, 'high' => 4.0, 'optimum' => 5]])
        ->and(OfficeScorecardsPage::ratingBar(null)['meter'])->toBeNull();
});
