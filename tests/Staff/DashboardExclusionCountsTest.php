<?php

use App\Actions\Analytics\RefreshCaseFacts;
use App\Actions\Cases\AddReportedParty;
use App\Filament\Pages\ExecutiveDashboardPage;
use App\Models\StaffUser;
use App\Support\Calendar\EthiopianCalendar;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| Leak tests per screen, the C17 counts below k (staff-console-map.md §8
| item 4, part b; issue #592; domain-model.md §5 rule 2; Q91, Q181).
| A case names official X, who heads office O, and X's line manager reads
| the dashboard for the whole region. Office O has three other cases that
| month, so the case keeps every count of X's offices under k = 5: X's
| dashboard is the same, cell for cell, with the case and without it. The
| line manager's is the same for each office, woreda and channel, and the
| office the case is in cannot be found by subtracting from the region's
| total. Synthetic directory, staff and cases only.
*/

/** A staff member who can sign in, with $role in $office, or across the region (null). */
function dxkStaff(string $email, string $role, ?string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-dxk';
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
function dxkMonth(): CarbonImmutable
{
    return CarbonImmutable::now(EthiopianCalendar::timezone())->startOfMonth()->subMonth();
}

/**
 * $count cases filed on the third of last month, straight into the table.
 *
 * @param  array<string, mixed>  $columns
 */
function dxkCases(int $count, array $columns): void
{
    static $n = 0;
    for ($i = 0; $i < $count; $i++) {
        $n++;
        $row = $columns + [
            'reference' => sprintf('GMS-2019-%06d', 592000 + $n),
            'created_at' => dxkMonth()->addDays(2)->setTime(9, 0)->toIso8601String(),
            'state' => 'registered',
            'channel' => 'web',
        ];
        DB::statement('SET LOCAL session_replication_role = replica');
        DB::insert('INSERT INTO cases.cases ('.implode(', ', array_keys($row)).') VALUES ('.implode(', ', array_fill(0, count($row), '?')).')', array_values($row));
        DB::statement('SET LOCAL session_replication_role = origin');
    }
}

/** A post in office O's one unit, under $parent. */
function dxkPosition(string $code, int $rank, ?string $parent = null): string
{
    $unit = DB::scalar('SELECT id FROM directory.units WHERE office_id = ?', [test()->office])
        ?? DB::scalar("INSERT INTO directory.units (office_id, code, name) VALUES (?, 'U-DXK', 'Synthetic unit Dxk') RETURNING id", [test()->office]);

    return (string) DB::scalar(
        "INSERT INTO directory.positions (unit_id, code, title, rank, parent_position_id) VALUES (?, ?, 'Synthetic post', ?, ?) RETURNING id",
        [$unit, $code, $rank, $parent],
    );
}

/**
 * What $user's dashboard shows for last month, by each grouping, as the
 * page lays it out; the facts rebuilt first.
 *
 * @return array<string, array<string, array<string, mixed>>>
 */
function dxkView(StaffUser $user): array
{
    app(RefreshCaseFacts::class)->handle();
    DB::statement('SET ROLE gms_staff');
    test()->actingAs($user);
    $page = Livewire::test(ExecutiveDashboardPage::class)->instance();
    $month = dxkMonth()->format('Y-m-d');

    $view = [];
    foreach (array_keys(ExecutiveDashboardPage::groupings()) as $by) {
        $view[$by] = $page->cells(['show' => ['from' => $month, 'to' => $month, 'by' => $by]]);
    }
    DB::statement('RESET ROLE');

    return $view;
}

/** The filed count of $group in $cells; null when hidden. */
function dxkFiled(array $cells, string $group): ?int
{
    return $cells[dxkMonth()->format('Y-m-d').'|'.$group]['filed'];
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Dxk');
    $this->approver = $this->staff('Approver Dxk');
    DB::statement('DELETE FROM directory.offices');
    DB::statement('DELETE FROM directory.woredas');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-DXK-O', 'Synthetic Office Dxk O') RETURNING id");
    $this->otherOffice = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-DXK-B', 'Synthetic Office Dxk B') RETURNING id");
    $this->woreda = (string) DB::scalar("INSERT INTO directory.woredas (code, name, kind) VALUES ('WOR-DXK-1', 'Synthetic Woreda Dxk 1', 'urban') RETURNING id");
    $this->otherWoreda = (string) DB::scalar("INSERT INTO directory.woredas (code, name, kind) VALUES ('WOR-DXK-2', 'Synthetic Woreda Dxk 2', 'urban') RETURNING id");

    // X heads office O; X's line manager reads the dashboard for the region.
    $this->official = dxkStaff('official.dxk@gms.invalid', 'office_head', $this->office);
    $this->manager = dxkStaff('manager.dxk@gms.invalid', 'president_office_viewer', null);
    $this->adder = dxkStaff('adder.dxk@gms.invalid', 'supervisor', null);
    $managerPost = dxkPosition('P-MGR-DXK', 9);
    $officialPost = dxkPosition('P-OFF-DXK', 7, $managerPost);
    DB::insert("INSERT INTO directory.officials (position_id, display_name, staff_user_id) VALUES (?, 'Synthetic Manager Dxk', ?)", [$managerPost, $this->manager->id]);
    $this->namedOfficial = (string) DB::scalar("INSERT INTO directory.officials (position_id, display_name, staff_user_id) VALUES (?, 'Synthetic Official Dxk', ?) RETURNING id", [$officialPost, $this->official->id]);

    // Last month: three other cases in office O, seven in office B, all on the web in woreda 2.
    dxkCases(3, ['lead_office_id' => $this->office, 'woreda_id' => $this->otherWoreda]);
    dxkCases(7, ['lead_office_id' => $this->otherOffice, 'woreda_id' => $this->otherWoreda]);

    Filament::setCurrentPanel(Filament::getPanel('staff'));
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

/** Files the case about X in office O, woreda 1, by SMS, and names X on it. */
function dxkNameTheOfficial(): string
{
    dxkCases(1, ['reference' => 'GMS-2019-592999', 'lead_office_id' => test()->office, 'woreda_id' => test()->woreda, 'channel' => 'sms']);
    $case = (string) DB::scalar("SELECT id FROM cases.cases WHERE reference = 'GMS-2019-592999'");
    app(AddReportedParty::class)->handle(test()->adder, $case, test()->office, test()->namedOfficial);

    return $case;
}

it('excludes X and X\'s line manager from the case', function () {
    $case = dxkNameTheOfficial();

    expect(DB::select('SELECT staff_id::text AS staff_id, source FROM cases.case_exclusions WHERE case_id = ? ORDER BY source', [$case]))
        ->toEqual([
            (object) ['staff_id' => $this->manager->id, 'source' => 'line_manager'],
            (object) ['staff_id' => $this->official->id, 'source' => 'reported_official'],
        ]);
});

it('shows X the same dashboard with the case as without it, by every grouping', function () {
    $without = dxkView($this->official);
    dxkNameTheOfficial();
    $with = dxkView($this->official);

    expect($with)->toEqual($without)
        ->and(array_keys($with))->toBe(['region', 'office', 'woreda', 'channel'])
        ->and(dxkFiled($with['region'], 'region'))->toBeNull()
        ->and(dxkFiled($with['office'], $this->office))->toBeNull()
        ->and(dxkFiled($with['woreda'], $this->woreda))->toBeNull()
        ->and(dxkFiled($with['channel'], 'sms'))->toBeNull();
});

it('shows the line manager the same office, woreda and channel figures, and only a region total of at least k moves', function () {
    $without = dxkView($this->manager);
    dxkNameTheOfficial();
    $with = dxkView($this->manager);

    expect($with['office'])->toEqual($without['office'])
        ->and($with['woreda'])->toEqual($without['woreda'])
        ->and($with['channel'])->toEqual($without['channel'])
        ->and(dxkFiled($without['region'], 'region'))->toBe(10)
        ->and(dxkFiled($with['region'], 'region'))->toBe(11);

    // Office O's 4 is hidden, and so is office B's 7, or 11 - 7 would give it.
    // Woreda 1's 1 is hidden, and so is woreda 2's 10, or 11 - 10 would give it.
    // The SMS channel's 1 is hidden among four other channels at 0.
    expect(dxkFiled($with['office'], $this->office))->toBeNull()
        ->and(dxkFiled($with['office'], $this->otherOffice))->toBeNull()
        ->and(dxkFiled($with['woreda'], $this->woreda))->toBeNull()
        ->and(dxkFiled($with['woreda'], $this->otherWoreda))->toBeNull()
        ->and(dxkFiled($with['channel'], 'sms'))->toBeNull()
        ->and(dxkFiled($with['channel'], 'web'))->toBe(10);
});
