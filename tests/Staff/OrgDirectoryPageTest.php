<?php

use App\Filament\Admin\Pages\OrgDirectoryPage;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use Filament\Facades\Filament;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The D01 organisation directory page, part a (issue #428), over
| OrgDirectory (#293). Fixtures by the test superuser; the site itself as
| gms_staff. Synthetic offices only.
*/

/** @param  list<string>  $roles */
function odpStaff(string $email, array $roles): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-odp';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    foreach ($roles as $role) {
        DB::insert(
            "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
            [$user->id, $role, test()->granter, test()->approver],
        );
    }

    return $user->refresh();
}

/** @return list<string> the titles of every notification sent so far */
function odpNotices(): array
{
    app(NotificationMailbox::class)->flush();
    $centre = new Notifications;
    $centre->mount();
    $centre->pullNotifications();

    return $centre->notifications->map(fn (Notification $n): string => (string) $n->getTitle())->values()->all();
}

/** @return ?array<string, mixed> the office ($officeId null) or that office's unit with $code, as stored */
function odpRow(string $code, ?string $officeId = null): ?array
{
    DB::statement('RESET ROLE');
    try {
        $row = $officeId === null
            ? DB::selectOne('SELECT code, name, woreda_id, active FROM directory.offices WHERE code = ?', [$code])
            : DB::selectOne('SELECT code, name, active FROM directory.units WHERE office_id = ? AND code = ?', [$officeId, $code]);
    } finally {
        DB::statement('SET ROLE gms_staff');
    }

    return $row === null ? null : (array) $row;
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Odp');
    $this->approver = $this->staff('Approver Odp');
    $this->owner = odpStaff('owner.odp@gms.invalid', ['content_owner']);
    $this->admin = odpStaff('admin.odp@gms.invalid', ['administrator']);
    $this->woreda = (string) DB::scalar("INSERT INTO directory.woredas (code, name, kind) VALUES ('W-ODP', 'Synthetic woreda Odp', 'urban') RETURNING id");
    $this->closedWoreda = (string) DB::scalar("INSERT INTO directory.woredas (code, name, kind, active) VALUES ('W-ODP-X', 'Synthetic closed woreda', 'rural', false) RETURNING id");
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name, woreda_id) VALUES ('OFF-ODP', 'Synthetic office Odp', ?) RETURNING id", [$this->woreda]);
    $regional = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('REG-ODP', 'Synthetic regional bureau') RETURNING id");
    DB::insert("INSERT INTO directory.units (office_id, code, name) VALUES (?, 'U-REG-ODP', 'Synthetic bureau unit')", [$regional]);
    $this->unit = (string) DB::scalar("INSERT INTO directory.units (office_id, code, name) VALUES (?, 'U-ODP-1', 'Synthetic unit one') RETURNING id", [$this->office]);
    DB::insert("INSERT INTO directory.units (office_id, code, name, active) VALUES (?, 'U-ODP-2', 'Synthetic unit two', false)", [$this->office]);
    DB::insert("INSERT INTO directory.positions (unit_id, code, title, rank) VALUES (?, 'P-ODP', 'Synthetic officer', 3)", [$this->unit]);
    DB::insert(
        "INSERT INTO config.reference_translations (entity_table, entity_id, field, locale, text, source_text, status, translated_by, approved_by, approved_at)
         VALUES ('directory.offices', ?, 'name', 'am', 'Synthetic am name', 'Synthetic office Odp', 'approved', ?, ?, now())",
        [$this->office, $this->granter, $this->approver],
    );
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('lets only content owners open the page', function () {
    $who = fn (StaffUser $user): bool => (function () use ($user): bool {
        $this->actingAs($user);

        return OrgDirectoryPage::canAccess();
    })->call($this);

    expect([$who($this->owner), $who($this->admin)])->toBe([true, false]);
});

it('serves the offices with their woreda, active units and translations', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->owner)->get('/admin/org-directory')->assertOk()
        ->assertSee('OFF-ODP')
        ->assertSee('Synthetic woreda Odp')
        ->assertSee('Regional')
        ->assertSee('1 of 2 active')
        ->assertSee('1 of 1 active')
        ->assertSee('am: name')
        ->assertSee('om: none');
    // The region tree above the table names the units (issue #1237); the table lists only the offices.
    expect(array_column(app(OrgDirectoryPage::class)->rows(), 'code'))->not->toContain('U-ODP-1');
});

it('refuses the page over HTTP to an administrator', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->admin)->get('/admin/org-directory')->assertForbidden();
});

it('adds a woreda office and a regional one, offering only active woredas', function () {
    $this->actingAs($this->owner);

    Livewire::test(OrgDirectoryPage::class)
        ->callAction('addOffice', data: ['code' => 'OFF-ODP-B', 'name' => '  Synthetic second office ', 'woreda_id' => $this->woreda])
        ->assertHasNoActionErrors()
        ->assertSee('OFF-ODP-B');
    Livewire::test(OrgDirectoryPage::class)
        ->callAction('addOffice', data: ['code' => 'REG-ODP-B', 'name' => 'Synthetic second bureau', 'woreda_id' => null])
        ->assertHasNoActionErrors();
    Livewire::test(OrgDirectoryPage::class)
        ->callAction('addOffice', data: ['code' => 'OFF-ODP-C', 'name' => 'Synthetic third office', 'woreda_id' => $this->closedWoreda])
        ->assertHasActionErrors(['woreda_id' => 'in']);
    Livewire::test(OrgDirectoryPage::class)
        ->callAction('addOffice', data: ['code' => 'OFF-ODP', 'name' => 'Synthetic taken', 'woreda_id' => null])
        ->assertActionDataSet(['code' => 'OFF-ODP', 'name' => 'Synthetic taken']);

    expect(odpNotices())->toBe(['Saved', 'Saved', 'Not changed'])
        ->and(odpRow('OFF-ODP-B'))->toBe(['code' => 'OFF-ODP-B', 'name' => 'Synthetic second office', 'woreda_id' => $this->woreda, 'active' => true])
        ->and(odpRow('REG-ODP-B')['woreda_id'])->toBeNull()
        ->and(odpRow('OFF-ODP-C'))->toBeNull();
});

it('checks the form before anything is sent', function () {
    $this->actingAs($this->owner);

    Livewire::test(OrgDirectoryPage::class)
        ->callAction('addOffice', data: ['code' => '1OFF', 'name' => 'X'])
        ->assertHasActionErrors(['code' => 'regex', 'name' => 'min']);

    expect(odpNotices())->toBe([])
        ->and(odpRow('1OFF'))->toBeNull();
});

it('edits an office, sending only what changed', function () {
    $this->actingAs($this->owner);

    Livewire::test(OrgDirectoryPage::class)
        ->mountTableAction('edit', $this->office)
        ->assertTableActionDataSet(['name' => 'Synthetic office Odp', 'active' => true])
        ->callMountedTableAction();
    Livewire::test(OrgDirectoryPage::class)
        ->callTableAction('edit', $this->office, ['name' => 'Synthetic office renamed', 'active' => false])
        ->assertHasNoTableActionErrors()
        ->assertSee('Synthetic office renamed');

    expect(odpNotices())->toBe(['Nothing changed', 'Saved'])
        ->and(odpRow('OFF-ODP'))->toBe(['code' => 'OFF-ODP', 'name' => 'Synthetic office renamed', 'woreda_id' => $this->woreda, 'active' => false]);
    Livewire::test(OrgDirectoryPage::class)
        ->assertSee('Not active')
        ->assertSee('am: none')
        ->assertActionHidden('back')
        ->assertActionHidden('addUnit')
        ->assertTableActionHidden('positions', $this->office);
});

it('opens an office\'s units, adds and edits one there, and goes back', function () {
    $this->actingAs($this->owner);

    $page = Livewire::test(OrgDirectoryPage::class)
        ->callTableAction('units', $this->office)
        ->assertSet('office', $this->office)
        ->assertSee('Units of OFF-ODP · Synthetic office Odp')
        ->assertSee('U-ODP-1')
        ->assertSee('U-ODP-2')
        ->assertTableColumnStateSet('positions', 1, $this->unit)
        ->assertActionHidden('addOffice')
        ->assertActionVisible('back')
        ->assertTableActionHidden('units', $this->unit);
    // The tree above names every unit (issue #1237); the table lists only this office's.
    expect(array_column($page->instance()->rows(), 'code'))->toBe(['U-ODP-1', 'U-ODP-2']);
    $page->callAction('addUnit', data: ['code' => 'U-ODP-3', 'name' => 'Synthetic unit three'])
        ->assertHasNoActionErrors();
    $page->callTableAction('edit', $this->unit, ['name' => 'Synthetic unit first', 'active' => false])
        ->assertHasNoTableActionErrors();
    $page->callAction('back')
        ->assertSet('office', null)
        ->assertSee('REG-ODP');

    expect(odpNotices())->toBe(['Saved', 'Saved'])
        ->and(odpRow('U-ODP-3', $this->office))->toBe(['code' => 'U-ODP-3', 'name' => 'Synthetic unit three', 'active' => true])
        ->and(odpRow('U-ODP-1', $this->office))->toBe(['code' => 'U-ODP-1', 'name' => 'Synthetic unit first', 'active' => false])
        ->and(odpRow('OFF-ODP')['name'])->toBe('Synthetic office Odp');
});

it('never lets the browser choose the office, and ignores one that does not exist', function () {
    $this->actingAs($this->owner);

    expect(fn () => Livewire::test(OrgDirectoryPage::class)->set('office', $this->office))
        ->toThrow(CannotUpdateLockedPropertyException::class);
    Livewire::test(OrgDirectoryPage::class)
        ->call('openOffice', '00000000-0000-7000-8000-000000000000')
        ->assertSet('office', null)
        ->assertSee('OFF-ODP');
});

/** @return ?array<string, mixed> the position with $code in the synthetic unit, as stored */
function odpPosition(string $code): ?array
{
    DB::statement('RESET ROLE');
    try {
        $row = DB::selectOne('SELECT code, title, rank, parent_position_id, active FROM directory.positions WHERE unit_id = ? AND code = ?', [test()->unit, $code]);
    } finally {
        DB::statement('SET ROLE gms_staff');
    }

    return $row === null ? null : (array) $row;
}

/** @return list<array<string, mixed>> the officials named like $like, as stored */
function odpOfficials(string $like): array
{
    DB::statement('RESET ROLE');
    try {
        return array_map(fn (object $r): array => (array) $r, DB::select(
            'SELECT display_name, position_id, active FROM directory.officials WHERE display_name LIKE ? ORDER BY display_name',
            [$like],
        ));
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/** The page, on the synthetic unit's positions. */
function odpPositions(): mixed
{
    return Livewire::test(OrgDirectoryPage::class)
        ->call('openOffice', test()->office)
        ->call('openUnit', test()->unit);
}

it('opens a unit\'s positions with their line manager and officials, and goes back to the units', function () {
    $this->actingAs($this->owner);
    $head = (string) DB::scalar("SELECT id FROM directory.positions WHERE code = 'P-ODP'");
    DB::statement('RESET ROLE');
    $deputy = (string) DB::scalar("INSERT INTO directory.positions (unit_id, code, title, rank, parent_position_id) VALUES (?, 'P-ODP-D', 'Synthetic deputy', 2, ?) RETURNING id", [$this->unit, $head]);
    DB::insert("INSERT INTO directory.officials (position_id, display_name, staff_user_id) VALUES (?, 'Synthetic Ato Odp', ?)", [$head, $this->owner->id]);
    DB::insert("INSERT INTO directory.officials (position_id, display_name, active) VALUES (?, 'Synthetic W/ro Odp', false)", [$head]);
    DB::statement('SET ROLE gms_staff');

    Livewire::test(OrgDirectoryPage::class)
        ->callTableAction('units', $this->office)
        ->callTableAction('positions', $this->unit)
        ->assertSet('unit', $this->unit)
        ->assertSee('Positions of OFF-ODP / U-ODP-1 · Synthetic unit one')
        ->assertSee('Synthetic deputy')
        ->assertTableColumnStateSet('line_manager', 'OFF-ODP / U-ODP-1 / P-ODP · Synthetic officer', $deputy)
        ->assertSee('Synthetic Ato Odp → Staff owner.odp@gms.invalid')
        ->assertSee('Synthetic W/ro Odp (not active)')
        ->assertSee('har: none')
        ->assertActionHidden('addUnit')
        ->assertActionVisible('addPosition')
        ->assertTableActionHidden('edit', $head)
        ->assertTableActionHidden('positions', $head)
        ->assertTableActionHidden('editOfficial', $deputy)
        ->assertTableActionVisible('editOfficial', $head)
        ->callAction('back')
        ->assertSet('unit', null)
        ->assertSet('office', $this->office)
        ->assertSee('U-ODP-2')
        ->assertTableColumnStateSet('positions', 2, $this->unit);
});

it('adds a position under a line manager, and edits it, sending only what changed', function () {
    $this->actingAs($this->owner);
    $head = (string) DB::scalar("SELECT id FROM directory.positions WHERE code = 'P-ODP'");

    odpPositions()
        ->callAction('addPosition', data: ['code' => 'P-ODP-2', 'title' => ' Synthetic clerk ', 'rank' => '1', 'parent_position_id' => $head])
        ->assertHasNoActionErrors();
    $clerk = (string) DB::scalar("SELECT id FROM directory.positions WHERE code = 'P-ODP-2'");
    odpPositions()
        ->mountTableAction('editPosition', $clerk)
        ->assertTableActionDataSet(['title' => 'Synthetic clerk', 'rank' => 1, 'parent_position_id' => $head, 'active' => true])
        ->callMountedTableAction();
    odpPositions()
        ->callTableAction('editPosition', $clerk, ['rank' => 4, 'parent_position_id' => null])
        ->assertHasNoTableActionErrors();
    odpPositions()
        ->callTableAction('editPosition', $head, ['parent_position_id' => $head])
        ->assertHasTableActionErrors(['parent_position_id' => 'in']);
    odpPositions()
        ->callAction('addPosition', data: ['code' => 'P-ODP-3', 'title' => 'Synthetic other', 'rank' => 21])
        ->assertHasActionErrors(['rank' => 'max']);

    expect(odpNotices())->toBe(['Saved', 'Nothing changed', 'Saved'])
        ->and(odpPosition('P-ODP-2'))->toBe(['code' => 'P-ODP-2', 'title' => 'Synthetic clerk', 'rank' => 4, 'parent_position_id' => null, 'active' => true])
        ->and(odpPosition('P-ODP')['parent_position_id'])->toBeNull()
        ->and(odpPosition('P-ODP-3'))->toBeNull();
});

it('adds an official, and edits, moves and retires one', function () {
    $this->actingAs($this->owner);
    $head = (string) DB::scalar("SELECT id FROM directory.positions WHERE code = 'P-ODP'");
    DB::statement('RESET ROLE');
    $other = (string) DB::scalar("INSERT INTO directory.positions (unit_id, code, title, rank) VALUES (?, 'P-ODP-B', 'Synthetic other post', 2) RETURNING id", [$this->unit]);
    $closed = (string) DB::scalar("INSERT INTO directory.positions (unit_id, code, title, rank, active) VALUES (?, 'P-ODP-X', 'Synthetic closed post', 2, false) RETURNING id", [$this->unit]);
    DB::statement('SET ROLE gms_staff');

    odpPositions()
        ->callTableAction('addOfficial', $head, ['display_name' => '  Synthetic Ato Kebede '])
        ->assertHasNoTableActionErrors();
    $official = (string) DB::scalar("SELECT id FROM directory.officials WHERE display_name = 'Synthetic Ato Kebede'");
    odpPositions()
        ->mountTableAction('editOfficial', $head)
        ->setTableActionData(['official_id' => $official])
        ->assertTableActionDataSet(['display_name' => 'Synthetic Ato Kebede', 'position_id' => $head, 'active' => true])
        ->callMountedTableAction();
    odpPositions()
        ->callTableAction('editOfficial', $head, ['official_id' => $official, 'display_name' => 'Synthetic Ato Kebede', 'position_id' => $closed, 'active' => true])
        ->assertHasTableActionErrors(['position_id' => 'in']);
    odpPositions()
        ->callTableAction('editOfficial', $head, ['official_id' => $official, 'display_name' => 'Synthetic Dr Kebede', 'position_id' => $other, 'active' => false])
        ->assertHasNoTableActionErrors();

    expect(odpNotices())->toBe(['Saved', 'Nothing changed', 'Saved'])
        ->and(odpOfficials('Synthetic%Kebede'))->toBe([['display_name' => 'Synthetic Dr Kebede', 'position_id' => $other, 'active' => false]]);
    odpPositions()->assertTableActionHidden('editOfficial', $head)->assertTableActionVisible('editOfficial', $other);
});

it('never lets the browser choose the unit, and ignores a unit of another office', function () {
    $this->actingAs($this->owner);
    $bureauUnit = (string) DB::scalar("SELECT id FROM directory.units WHERE code = 'U-REG-ODP'");

    expect(fn () => Livewire::test(OrgDirectoryPage::class)->set('unit', $this->unit))
        ->toThrow(CannotUpdateLockedPropertyException::class);
    Livewire::test(OrgDirectoryPage::class)
        ->call('openUnit', $this->unit)
        ->assertSet('unit', null);
    Livewire::test(OrgDirectoryPage::class)
        ->call('openOffice', $this->office)
        ->call('openUnit', $bureauUnit)
        ->assertSet('unit', null)
        ->assertSee('U-ODP-1');
    odpPositions()
        ->assertSet('unit', $this->unit)
        ->call('openOffice', $this->office)
        ->assertSet('unit', null)
        ->assertSee('U-ODP-2');
});

it('shows the region as a tree of offices and units with what each holds, and opens one from it (D01, issue #1237)', function () {
    DB::statement('RESET ROLE');
    $position = (string) DB::scalar("SELECT id FROM directory.positions WHERE code = 'P-ODP'");
    DB::insert("INSERT INTO directory.officials (position_id, display_name, shown_to_citizens, staff_user_id) VALUES (?, 'Synthetic official Odp', true, ?)", [$position, $this->admin->id]);
    DB::insert("INSERT INTO directory.officials (position_id, display_name, active) VALUES (?, 'Synthetic former official Odp', false)", [$position]);
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->owner);

    $page = Livewire::test(OrgDirectoryPage::class)
        ->assertSeeInOrder([
            'Region',
            'OFF-ODP · Synthetic office Odp', 'Synthetic woreda Odp',
            'U-ODP-1 · Synthetic unit one', '1 position', '1 official', '1 linked', '1 listed for filers',
            'U-ODP-2 · Synthetic unit two', '0 positions', 'not active',
            'REG-ODP · Synthetic regional bureau', 'Regional', 'U-REG-ODP · Synthetic bureau unit',
        ]);
    $tree = $page->instance()->regionTree();
    $office = array_values(array_filter($tree, fn (array $o): bool => $o['id'] === $this->office))[0];
    expect($office['units'][0])->toMatchArray(['label' => 'U-ODP-1 · Synthetic unit one', 'positions' => 1, 'officials' => 1, 'linked' => 1, 'shown' => 1, 'open' => false])
        ->and($office['units'][1])->toMatchArray(['active' => false, 'positions' => 0, 'officials' => 0]);

    $page->call('openTreeUnit', $this->office, $this->unit)
        ->assertSet('office', $this->office)
        ->assertSet('unit', $this->unit);
    expect($page->instance()->regionTree()[array_search($office, $tree, true)]['units'][0]['open'])->toBeTrue();
    $page->call('openTreeUnit', $this->office, 'not-a-unit')
        ->assertSet('office', $this->office)
        ->assertSet('unit', null)
        ->call('openTreeUnit', 'not-an-office', $this->unit)
        ->assertSet('office', null)
        ->assertSet('unit', null);
});
