<?php

use App\Actions\Analytics\RefreshCaseFacts;
use App\Filament\Pages\ExecutiveDashboardPage;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use App\Support\Calendar\EthiopianCalendar;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C17 executive dashboard page (issue #550; issue #246; Q91), for the
| President's Office viewer and an office head. Synthetic cases written
| straight into the tables by the test superuser with the triggers off,
| filed last month; the facts rebuilt; then the site as gms_staff.
*/

/** A staff member who can sign in, with $role across the region, or in $office. */
function edpStaff(string $email, string $role, ?string $office = null): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-edp';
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

/** The first day of last month, Addis Ababa time. */
function edpMonth(int $back = 1): CarbonImmutable
{
    return CarbonImmutable::now(EthiopianCalendar::timezone())->startOfMonth()->subMonths($back);
}

/**
 * A case filed on the third of last month, straight into the table; a
 * closed one with a resolution clock met on time or not.
 *
 * @param  array<string, mixed>  $columns
 */
function edpCase(array $columns = [], bool $onTime = true): string
{
    static $n = 0;
    $n++;
    $filed = edpMonth()->addDays(2)->setTime(9, 0);
    $columns += [
        'reference' => sprintf('GMS-2019-%06d', 550000 + $n),
        'created_at' => $filed->toIso8601String(),
        'state' => 'registered',
        'channel' => 'web',
        'lead_office_id' => test()->officeA,
        'woreda_id' => test()->woreda,
    ];
    if ($columns['state'] === 'closed') {
        $columns += ['closed_at' => $filed->addDays(10)->toIso8601String(), 'closure_reason' => 'resolved'];
    }

    DB::statement('SET LOCAL session_replication_role = replica');
    $id = (string) DB::scalar(
        'INSERT INTO cases.cases ('.implode(', ', array_keys($columns)).') VALUES ('.implode(', ', array_fill(0, count($columns), '?')).') RETURNING id',
        array_values($columns),
    );
    if ($columns['state'] === 'closed') {
        DB::insert(
            "INSERT INTO sla.case_clocks (case_id, kind, generation, policy_version_id, started_at, original_due_at, due_at, stopped_at, met_original)
             VALUES (?, 'resolution', 1, gen_random_uuid(), ?, ?, ?, ?, ?)",
            [$id, $columns['created_at'], $columns['closed_at'], $columns['closed_at'], $columns['closed_at'], $onTime],
        );
    }
    DB::statement('SET LOCAL session_replication_role = origin');

    return $id;
}

/** The filters, as the table takes them. */
function edpShow(array $show): array
{
    return ['show' => [...['from' => edpMonth(11)->format('Y-m-d'), 'to' => edpMonth(0)->format('Y-m-d'), 'by' => 'region'], ...$show]];
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Edp');
    $this->approver = $this->staff('Approver Edp');
    DB::statement('DELETE FROM directory.offices');
    DB::statement('DELETE FROM directory.woredas');
    $this->officeA = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-EDP-A', 'Synthetic Office Edp A') RETURNING id");
    $this->officeB = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-EDP-B', 'Synthetic Office Edp B') RETURNING id");
    $this->woreda = (string) DB::scalar("INSERT INTO directory.woredas (code, name, kind) VALUES ('WOR-EDP', 'Synthetic Woreda Edp', 'urban') RETURNING id");
    $this->viewer = edpStaff('viewer.edp@gms.invalid', 'president_office_viewer');
    $this->head = edpStaff('head.edp@gms.invalid', 'office_head', $this->officeA);
    $this->officer = edpStaff('officer.edp@gms.invalid', 'case_officer', $this->officeA);
    $this->auditor = edpStaff('auditor.edp@gms.invalid', 'auditor');

    // Six cases filed last month: one still open, five closed in 10 days,
    // four of them on time; one appealed; ratings 4, 4, 3, 5 and 2.
    edpCase(['appeal_count' => 1]);
    foreach ([4, 4, 3, 5, 2] as $i => $score) {
        $id = edpCase(['state' => 'closed', 'channel' => 'paper'], $i !== 0);
        DB::statement('SET LOCAL session_replication_role = replica');
        DB::insert('INSERT INTO cases.ratings (case_id, score) VALUES (?, ?)', [$id, $score]);
        DB::statement('SET LOCAL session_replication_role = origin');
    }

    Filament::setCurrentPanel(Filament::getPanel('staff'));
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('is for the President\'s Office viewer and an office head only', function () {
    DB::statement('SET ROLE gms_staff');
    $who = fn (StaffUser $user): bool => (function () use ($user): bool {
        $this->actingAs($user);

        return ExecutiveDashboardPage::canAccess();
    })->call($this);

    expect(ExecutiveDashboardPage::canAccess())->toBeFalse()
        ->and([$who($this->viewer), $who($this->head), $who($this->officer), $who($this->auditor)])->toBe([true, true, false, false]);

    StaffSession::start(session()->driver());
    $this->actingAs($this->viewer)->get('/executive-dashboard')->assertOk()
        ->assertSee('Executive dashboard')->assertSee('A count under 5 is hidden')->assertSee('The figures have not been built yet.');
});

it('refuses the page over HTTP to a case officer', function () {
    DB::statement('SET ROLE gms_staff');
    StaffSession::start(session()->driver());

    $this->actingAs($this->officer)->get('/executive-dashboard')->assertForbidden();
});

it('shows the region month by month, hiding small counts and rates over too few cases', function () {
    app(RefreshCaseFacts::class)->handle();
    $built = DB::scalar("SELECT to_char(built_at AT TIME ZONE 'Africa/Addis_Ababa', 'YYYY-MM-DD HH24:MI') FROM analytics.facts_built");
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->viewer);

    $page = Livewire::test(ExecutiveDashboardPage::class);
    $cells = $page->instance()->cells(edpShow([]));
    $last = edpMonth()->format('Y-m-d');

    expect(array_keys($cells))->toBe(array_map(fn (int $back): string => edpMonth($back)->format('Y-m-d').'|region', range(11, 0)))
        ->and($cells["{$last}|region"])->toMatchArray([
            'month_name' => edpMonth()->format('F Y'), 'group_name' => 'The whole region',
            'filed' => 6, 'still_open' => null, 'at_l3' => null,
            'on_time' => '80%', 'median' => '10.0', 'appeals' => '17%', 'rating' => '3.6 / 5',
        ])
        ->and($cells[edpMonth(2)->format('Y-m-d').'|region'])->toMatchArray(['filed' => null, 'on_time' => null, 'median' => null, 'appeals' => null, 'rating' => null])
        ->and($page->instance()->builtAt)->toBe($built);

    $placeholders = array_map(fn (string $column): mixed => $page->instance()->getTable()->getColumn($column)?->getPlaceholder(), ['filed', 'still_open', 'at_l3', 'on_time', 'median', 'appeals', 'rating']);
    expect($placeholders)->toBe(['Hidden', 'Hidden', 'Hidden', 'Too few', 'Too few', 'Too few', 'Too few']);

    $page->assertSeeInOrder([edpMonth()->format('F Y'), 'The whole region', '6', 'Hidden', 'Hidden', '80%', '10.0', '17%', '3.6 / 5'])
        ->assertSee('Too few')
        ->assertSee("Figures as of {$built}.");
});

it('groups by office, woreda or channel, and an office head sees only their offices', function () {
    // Two hidden offices, so office A's count need not be hidden as well.
    $officeC = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-EDP-C', 'Synthetic Office Edp C') RETURNING id");
    app(RefreshCaseFacts::class)->handle();
    DB::statement('SET ROLE gms_staff');
    $last = edpMonth()->format('Y-m-d');
    $one = ['from' => $last, 'to' => $last];

    $this->actingAs($this->viewer);
    $page = Livewire::test(ExecutiveDashboardPage::class);
    $offices = $page->instance()->cells(edpShow([...$one, 'by' => 'office']));
    $woredas = $page->instance()->cells(edpShow([...$one, 'by' => 'woreda']));
    $channels = $page->instance()->cells(edpShow([...$one, 'by' => 'channel']));

    expect(array_column($offices, 'group_name', 'group'))->toEqualCanonicalizing([$this->officeA => 'Synthetic Office Edp A', $this->officeB => 'Synthetic Office Edp B', $officeC => 'Synthetic Office Edp C'])
        ->and($offices["{$last}|{$this->officeA}"]['filed'])->toBe(6)
        ->and($offices["{$last}|{$this->officeB}"]['filed'])->toBeNull()
        ->and(array_column($woredas, 'group_name'))->toBe(['Synthetic Woreda Edp'])
        ->and(array_column($channels, 'group_name', 'group'))->toEqualCanonicalizing([
            'web' => 'Website', 'app' => 'Mobile app', 'sms' => 'SMS', 'telegram' => 'Telegram', 'assisted' => 'Assisted at a desk', 'paper' => 'Paper form',
        ])
        ->and($channels["{$last}|paper"]['filed'])->toBe(5)
        ->and($channels["{$last}|web"]['filed'])->toBeNull();

    $page->filterTable('show', edpShow([...$one, 'by' => 'office'])['show'])
        ->assertSeeInOrder(['Synthetic Office Edp A', '6'])->assertSee('Synthetic Office Edp B');

    $this->actingAs($this->head);
    $head = Livewire::test(ExecutiveDashboardPage::class);
    expect(array_column($head->instance()->cells(edpShow([...$one, 'by' => 'office'])), 'group_name'))->toBe(['Synthetic Office Edp A']);
});

it('says why when the months cannot be used', function () {
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->viewer);
    $page = Livewire::test(ExecutiveDashboardPage::class);
    $message = 'Choose a first month no later than the last, at most 24 months apart, and a grouping.';

    expect($page->instance()->cells(edpShow(['from' => edpMonth(0)->format('Y-m-d'), 'to' => edpMonth(1)->format('Y-m-d')])))->toBe([])
        ->and($page->instance()->problem)->toBe($message)
        ->and($page->instance()->cells(edpShow(['from' => edpMonth(30)->format('Y-m-d')])))->toBe([])
        ->and($page->instance()->problem)->toBe($message)
        ->and($page->instance()->cells(edpShow(['by' => 'kebele'])))->toBe([])
        ->and($page->instance()->cells(edpShow([])))->toHaveCount(12)
        ->and(array_keys($page->instance()->cells(null)))->toBe(array_map(fn (int $back): string => edpMonth($back)->format('Y-m-d').'|region', range(11, 0)))
        ->and($page->instance()->problem)->toBeNull();

    $page->filterTable('show', edpShow(['from' => edpMonth(0)->format('Y-m-d'), 'to' => edpMonth(1)->format('Y-m-d')])['show'])
        ->assertSee($message);
});

it('says so when the person\'s role ended after the page opened', function () {
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->viewer);
    $page = Livewire::test(ExecutiveDashboardPage::class);

    DB::statement('RESET ROLE');
    DB::update("UPDATE access.role_assignments SET valid_from = now() - interval '1 day', valid_to = now() - interval '1 minute' WHERE staff_user_id = ?", [$this->viewer->id]);
    DB::statement('SET ROLE gms_staff');

    expect($page->instance()->cells(edpShow([])))->toBe([])
        ->and($page->instance()->problem)->toBe('Only the President\'s Office viewer or an office head reads the dashboard.');
});

it('offers the last 60 months, newest first, and shows rates as whole percentages', function () {
    $months = ExecutiveDashboardPage::months();

    expect($months)->toHaveCount(60)
        ->and(array_key_first($months))->toBe(edpMonth(0)->format('Y-m-d'))
        ->and(array_key_last($months))->toBe(edpMonth(59)->format('Y-m-d'))
        ->and($months[edpMonth(0)->format('Y-m-d')])->toBe(edpMonth(0)->format('F Y'))
        ->and(ExecutiveDashboardPage::percent(0.8))->toBe('80%')
        ->and(ExecutiveDashboardPage::percent(0.125))->toBe('13%')
        ->and(ExecutiveDashboardPage::percent(null))->toBeNull()
        ->and(array_keys(ExecutiveDashboardPage::groupings()))->toBe(['region', 'office', 'woreda', 'channel']);
});
