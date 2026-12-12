<?php

use App\Filament\Admin\Pages\WalkInLocationsPage;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use Filament\Facades\Filament;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The D01 part c walk-in locations page (issue #432; Q135), over
| WalkInPoints (#350). Fixtures by the test superuser; the site itself as
| gms_staff. Synthetic offices and places only.
*/

/** @param  list<string>  $roles */
function wipStaff(string $email, array $roles): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-wip';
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
function wipNotices(): array
{
    app(NotificationMailbox::class)->flush();
    $centre = new Notifications;
    $centre->mount();
    $centre->pullNotifications();

    return $centre->notifications->map(fn (Notification $n): string => (string) $n->getTitle())->values()->all();
}

/** Runs $callback as the test superuser, then goes back to gms_staff. */
function wipOwner(Closure $callback): mixed
{
    DB::statement('RESET ROLE');

    try {
        return $callback();
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/**
 * Every point as "office kebele days opens-closes active", as stored.
 *
 * @return list<string>
 */
function wipPoints(): array
{
    return wipOwner(fn (): array => array_map(fn (object $p): string => "{$p->office} {$p->kebele} {$p->days} {$p->hours} ".($p->active ? 'active' : 'not-active'), DB::select(
        "SELECT o.code AS office, coalesce(k.code, '-') AS kebele, p.days::text AS days,
                to_char(p.opens, 'HH24:MI') || '-' || to_char(p.closes, 'HH24:MI') AS hours, p.active
           FROM directory.walk_in_points p JOIN directory.offices o ON o.id = p.office_id
           LEFT JOIN directory.kebeles k ON k.id = p.kebele_id
          ORDER BY o.code, k.code NULLS FIRST",
    )));
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Wip');
    $this->approver = $this->staff('Approver Wip');
    $this->owner = wipStaff('owner.wip@gms.invalid', ['content_owner']);
    $this->admin = wipStaff('admin.wip@gms.invalid', ['administrator']);
    $this->woreda = (string) DB::scalar("INSERT INTO directory.woredas (code, name, kind) VALUES ('W-WIP1', 'Woreda wip', 'urban') RETURNING id");
    $this->otherWoreda = (string) DB::scalar("INSERT INTO directory.woredas (code, name, kind) VALUES ('W-WIP2', 'Second woreda wip', 'rural') RETURNING id");
    $this->closedWoreda = (string) DB::scalar("INSERT INTO directory.woredas (code, name, kind, active) VALUES ('W-WIP3', 'Closed woreda wip', 'rural', false) RETURNING id");
    $this->kebele = (string) DB::scalar("INSERT INTO directory.kebeles (woreda_id, code, name) VALUES (?, 'K-WIP1', 'Kebele wip') RETURNING id", [$this->woreda]);
    $this->closedKebele = (string) DB::scalar("INSERT INTO directory.kebeles (woreda_id, code, name, active) VALUES (?, 'K-WIP0', 'Closed kebele wip', false) RETURNING id", [$this->woreda]);
    $this->farKebele = (string) DB::scalar("INSERT INTO directory.kebeles (woreda_id, code, name) VALUES (?, 'K-WIP2', 'Far kebele wip') RETURNING id", [$this->otherWoreda]);
    $this->lostKebele = (string) DB::scalar("INSERT INTO directory.kebeles (woreda_id, code, name) VALUES (?, 'K-WIP3', 'Lost kebele wip') RETURNING id", [$this->closedWoreda]);
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name, woreda_id) VALUES ('OFF-WIP-A', 'Woreda office wip', ?) RETURNING id", [$this->woreda]);
    $this->region = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-WIP-R', 'Regional office wip') RETURNING id");
    $this->closedOffice = (string) DB::scalar("INSERT INTO directory.offices (code, name, active) VALUES ('OFF-WIP-X', 'Closed office wip', false) RETURNING id");
    $this->point = (string) DB::scalar(
        "INSERT INTO directory.walk_in_points (office_id, kebele_id, days, opens, closes) VALUES (?, NULL, '{1,2,3,4,5}', '08:30', '17:30') RETURNING id",
        [$this->region],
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

        return WalkInLocationsPage::canAccess();
    })->call($this);

    expect([$who($this->owner), $who($this->admin)])->toBe([true, false]);
});

it('serves the locations with the office, the desk, the days and the hours', function () {
    StaffSession::start(session()->driver());
    wipOwner(fn () => DB::insert(
        "INSERT INTO directory.walk_in_points (office_id, kebele_id, days, opens, closes, active) VALUES (?, ?, '{6}', '09:00', '12:00', false)",
        [$this->office, $this->kebele],
    ));

    $this->actingAs($this->owner)->get('/admin/walk-in-locations')->assertOk()
        ->assertSeeInOrder(['OFF-WIP-R · Regional office wip', 'At the office', 'Monday, Tuesday, Wednesday, Thursday, Friday', '08:30–17:30', 'Active'])
        ->assertSeeInOrder(['OFF-WIP-A · Woreda office wip', 'Kebele wip', 'Saturday', '09:00–12:00', 'Not active']);
});

it('refuses the page over HTTP to an administrator', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->admin)->get('/admin/walk-in-locations')->assertForbidden();
});

it('adds a kebele desk of the office\'s woreda, and any active kebele for a regional office', function () {
    $this->actingAs($this->owner);

    Livewire::test(WalkInLocationsPage::class)
        ->callAction('add', data: ['office_id' => $this->office, 'kebele_id' => $this->kebele, 'days' => ['3', '1', '1'], 'opens' => '08:00', 'closes' => '12:30'])
        ->assertHasNoActionErrors();
    Livewire::test(WalkInLocationsPage::class)
        ->callAction('add', data: ['office_id' => $this->region, 'kebele_id' => $this->farKebele, 'days' => ['7'], 'opens' => '13:00', 'closes' => '16:00'])
        ->assertHasNoActionErrors();

    expect(wipNotices())->toBe(['Saved', 'Saved'])
        ->and(wipPoints())->toBe([
            'OFF-WIP-A K-WIP1 {1,3} 08:00-12:30 active',
            'OFF-WIP-R - {1,2,3,4,5} 08:30-17:30 active',
            'OFF-WIP-R K-WIP2 {7} 13:00-16:00 active',
        ]);
});

it('offers only active offices, and only the active kebeles of active woredas a desk may be at', function () {
    $this->actingAs($this->owner);

    Livewire::test(WalkInLocationsPage::class)
        ->callAction('add', data: ['office_id' => $this->office, 'kebele_id' => $this->farKebele, 'days' => ['1'], 'opens' => '08:00', 'closes' => '12:00'])
        ->assertHasActionErrors(['kebele_id' => 'in']);
    Livewire::test(WalkInLocationsPage::class)
        ->callAction('add', data: ['office_id' => $this->office, 'kebele_id' => $this->closedKebele, 'days' => ['1'], 'opens' => '08:00', 'closes' => '12:00'])
        ->assertHasActionErrors(['kebele_id' => 'in']);
    Livewire::test(WalkInLocationsPage::class)
        ->callAction('add', data: ['office_id' => $this->region, 'kebele_id' => $this->lostKebele, 'days' => ['1'], 'opens' => '08:00', 'closes' => '12:00'])
        ->assertHasActionErrors(['kebele_id' => 'in']);
    Livewire::test(WalkInLocationsPage::class)
        ->callAction('add', data: ['office_id' => $this->closedOffice, 'days' => ['1'], 'opens' => '08:00', 'closes' => '12:00'])
        ->assertHasActionErrors(['office_id' => 'in']);

    expect(wipNotices())->toBe([])
        ->and(wipPoints())->toBe(['OFF-WIP-R - {1,2,3,4,5} 08:30-17:30 active']);
});

it('clears the kebele desk when another office is chosen', function () {
    $this->actingAs($this->owner);

    Livewire::test(WalkInLocationsPage::class)
        ->mountAction('add')
        ->setActionData(['office_id' => $this->office, 'kebele_id' => $this->kebele])
        ->assertActionDataSet(['kebele_id' => $this->kebele])
        ->setActionData(['office_id' => $this->region])
        ->assertActionDataSet(['office_id' => $this->region, 'kebele_id' => null]);
});

it('checks the form before anything is sent', function () {
    $this->actingAs($this->owner);

    Livewire::test(WalkInLocationsPage::class)
        ->callAction('add', data: ['office_id' => null, 'days' => [], 'opens' => '8:30', 'closes' => '24:00'])
        ->assertHasActionErrors(['office_id' => 'required', 'days' => 'required', 'opens' => 'regex', 'closes' => 'regex']);
    Livewire::test(WalkInLocationsPage::class)
        ->callAction('add', data: ['office_id' => $this->office, 'days' => ['8'], 'opens' => '08:00', 'closes' => '12:00'])
        ->assertHasActionErrors(['days.0' => 'in']);

    expect(wipNotices())->toBe([])
        ->and(wipPoints())->toBe(['OFF-WIP-R - {1,2,3,4,5} 08:30-17:30 active']);
});

it('shows the database refusing a second desk at one place or a closing time first, and keeps what was typed', function () {
    $this->actingAs($this->owner);

    Livewire::test(WalkInLocationsPage::class)
        ->callAction('add', data: ['office_id' => $this->region, 'days' => ['2'], 'opens' => '09:00', 'closes' => '10:00'])
        ->assertActionDataSet(['office_id' => $this->region, 'opens' => '09:00']);
    Livewire::test(WalkInLocationsPage::class)
        ->callAction('add', data: ['office_id' => $this->office, 'days' => ['2'], 'opens' => '15:00', 'closes' => '09:00'])
        ->assertActionDataSet(['office_id' => $this->office, 'closes' => '09:00']);

    expect(wipNotices())->toBe(['Not changed', 'Not changed'])
        ->and(wipPoints())->toBe(['OFF-WIP-R - {1,2,3,4,5} 08:30-17:30 active']);
});

it('edits only what changed, and says when nothing did', function () {
    $this->actingAs($this->owner);

    Livewire::test(WalkInLocationsPage::class)
        ->mountTableAction('edit', $this->point)
        ->assertTableActionDataSet(['days' => ['1', '2', '3', '4', '5'], 'opens' => '08:30', 'closes' => '17:30', 'active' => true])
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors();
    Livewire::test(WalkInLocationsPage::class)
        ->callTableAction('edit', $this->point, ['days' => ['5', '4', '3', '2', '1', '1'], 'opens' => '08:30', 'closes' => '17:30', 'active' => true])
        ->assertHasNoTableActionErrors();
    Livewire::test(WalkInLocationsPage::class)
        ->callTableAction('edit', $this->point, ['days' => ['6'], 'closes' => '12:00', 'active' => false])
        ->assertHasNoTableActionErrors();
    $audited = wipOwner(fn (): string => (string) DB::scalar(
        "SELECT string_agg(action, ',' ORDER BY id) FROM audit.events WHERE subject = ?",
        ["directory.walk_in_points:{$this->point}"],
    ));

    expect(wipNotices())->toBe(['Nothing changed', 'Nothing changed', 'Saved'])
        ->and(wipPoints())->toBe(['OFF-WIP-R - {6} 08:30-12:00 not-active'])
        ->and($audited)->toBe('directory.created,directory.updated');
    Livewire::test(WalkInLocationsPage::class)->assertSee('Not active');
});

it('changes one field at a time and refuses a closing time before the opening time', function () {
    $this->actingAs($this->owner);

    Livewire::test(WalkInLocationsPage::class)
        ->callTableAction('edit', $this->point, ['opens' => '07:45'])
        ->assertHasNoTableActionErrors();
    Livewire::test(WalkInLocationsPage::class)
        ->callTableAction('edit', $this->point, ['opens' => '18:00'])
        ->assertTableActionDataSet(['opens' => '18:00']);

    expect(wipNotices())->toBe(['Saved', 'Not changed'])
        ->and(wipPoints())->toBe(['OFF-WIP-R - {1,2,3,4,5} 07:45-17:30 active']);
});
