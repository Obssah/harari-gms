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
        ->assertSee('om: none')
        ->assertDontSee('U-ODP-1');
});

it('refuses the page over HTTP to an administrator', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->admin)->get('/admin/org-directory')->assertForbidden();
});

it('adds a woreda office and a regional one, offering only active woredas', function () {
    $this->actingAs($this->owner);

    Livewire::test(OrgDirectoryPage::class)
        ->callAction('addOffice', data: ['code' => 'OFF-ODP-B', 'name' => '  Synthetic second office ', 'woreda_id' => $this->woreda])
        ->assertHasNoActionErrors();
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
        ->assertHasNoTableActionErrors();

    expect(odpNotices())->toBe(['Nothing changed', 'Saved'])
        ->and(odpRow('OFF-ODP'))->toBe(['code' => 'OFF-ODP', 'name' => 'Synthetic office renamed', 'woreda_id' => $this->woreda, 'active' => false]);
    Livewire::test(OrgDirectoryPage::class)
        ->assertSee('Not active')
        ->assertSee('am: none')
        ->assertActionHidden('back')
        ->assertActionHidden('addUnit');
});

it('opens an office\'s units, adds and edits one there, and goes back', function () {
    $this->actingAs($this->owner);

    $page = Livewire::test(OrgDirectoryPage::class)
        ->callTableAction('units', $this->office)
        ->assertSet('office', $this->office)
        ->assertSee('Units of OFF-ODP · Synthetic office Odp')
        ->assertSee('U-ODP-1')
        ->assertSee('U-ODP-2')
        ->assertDontSee('U-REG-ODP')
        ->assertTableColumnStateSet('positions', 1, $this->unit)
        ->assertActionHidden('addOffice')
        ->assertActionVisible('back')
        ->assertTableActionHidden('units', $this->unit);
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
