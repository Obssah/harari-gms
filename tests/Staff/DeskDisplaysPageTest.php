<?php

use App\Filament\Admin\Pages\DeskDisplaysPage;
use App\Models\StaffUser;
use App\Support\Crypto\DisplayCode;
use Filament\Facades\Filament;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The citizen displays page in the admin panel (C14; ADR-0030, proposed;
| issue #623; Q184), part b. Fixtures by the test superuser; the site
| itself as gms_staff. Synthetic offices, people and displays only.
*/

function dpgStaff(string $email, ?string $role): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-dpg';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    if ($role !== null) {
        DB::insert(
            "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
            [$user->id, $role, test()->granter, test()->approver],
        );
    }

    return $user->refresh();
}

/** $user's current authenticator code. */
function dpgCode(StaffUser $user): string
{
    // Each step-up in a test stands for a fresh code, so forget the last one taken.
    Cache::flush();

    return (new Google2FA)->getCurrentOtp((string) $user->getAppAuthenticationSecret());
}

function dpgWrong(StaffUser $user): string
{
    return dpgCode($user) === '000000' ? '111111' : '000000';
}

/** Runs $callback as the test superuser, then goes back to gms_staff. */
function dpgOwner(Closure $callback): mixed
{
    DB::statement('RESET ROLE');

    try {
        return $callback();
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/** @return list<object{name: string, walk_in_point_id: string, code_sha256: ?string, enrolled: bool, retired: bool}> */
function dpgDisplays(): array
{
    return dpgOwner(fn () => DB::select(
        "SELECT name, walk_in_point_id, encode(code_sha256, 'hex') AS code_sha256, enrolled_at IS NOT NULL AS enrolled, retired_at IS NOT NULL AS retired
           FROM intake.desk_displays ORDER BY registered_at",
    ));
}

/** @return list<string> the audit actions recorded for $user, oldest first */
function dpgEvents(StaffUser $user): array
{
    return dpgOwner(fn () => array_map(fn (object $r): string => $r->action, DB::select('SELECT action FROM audit.events WHERE actor_ref = ? ORDER BY id', [$user->id])));
}

/** @return list<string> the titles of every notification sent so far, in order */
function dpgNotices(): array
{
    app(NotificationMailbox::class)->flush();
    $centre = new Notifications;
    $centre->mount();
    $centre->pullNotifications();

    return $centre->notifications->map(fn (Notification $n): string => (string) $n->getTitle())->values()->all();
}

/** Enrols the display waiting for $code, as the citizen site would. */
function dpgEnrol(string $code): void
{
    dpgOwner(fn () => DB::select(
        "SELECT citizen.enrol_desk_display(decode(?, 'hex'), decode(?, 'hex'), decode(?, 'hex'))",
        [bin2hex(DisplayCode::hash($code)), '04'.str_repeat('1f', 64), hash('sha256', 'synthetic-display-token-dpg')],
    ));
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Dpg');
    $this->approver = $this->staff('Approver Dpg');
    $office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-DPG-A', 'Synthetic desk office') RETURNING id");
    $this->point = (string) DB::scalar("INSERT INTO directory.walk_in_points (office_id, days, opens, closes) VALUES (?, '{1,2,3,4,5}', '08:30', '17:00') RETURNING id", [$office]);
    $closedOffice = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-DPG-B', 'Synthetic closed office') RETURNING id");
    $this->closed = (string) DB::scalar("INSERT INTO directory.walk_in_points (office_id, days, opens, closes, active) VALUES (?, '{6}', '09:00', '12:00', false) RETURNING id", [$closedOffice]);
    $this->admin = dpgStaff('admin.dpg@gms.invalid', 'administrator');
    $this->owner = dpgStaff('owner.dpg@gms.invalid', 'content_owner');
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    DB::statement('SET ROLE gms_staff');
});

it('opens to administrators only', function () {
    $this->actingAs($this->admin);
    expect(DeskDisplaysPage::canAccess())->toBeTrue();
    Livewire::test(DeskDisplaysPage::class)->assertOk()->assertSee('No citizen display yet.');

    $this->actingAs($this->owner);
    expect(DeskDisplaysPage::canAccess())->toBeFalse();
    Livewire::test(DeskDisplaysPage::class)->assertForbidden();
});

it('registers a display with a fresh code, shows its one-time code once, and keeps only its hash', function () {
    $this->actingAs($this->admin);

    $page = Livewire::test(DeskDisplaysPage::class)
        ->callAction('register', ['walk_in_point_id' => $this->point, 'name' => '  Desk 1, left  ', 'step_up_code' => dpgCode($this->admin)])
        ->assertHasNoActionErrors();

    $code = $page->get('enrolmentCode');
    expect($code)->toMatch('/^[0-9A-HJKMNP-TV-Z]{4}-[0-9A-HJKMNP-TV-Z]{4}-[0-9A-HJKMNP-TV-Z]{4}$/')
        ->and($page->get('enrolmentFor'))->toBe('Desk 1, left')
        ->and(dpgNotices())->toBe(['Saved'])
        ->and(dpgEvents($this->admin))->toBe(['auth.step_up', 'desk_display.registered']);
    $page->assertSee($code)->assertSee('Waiting for enrolment')->assertSee('OFF-DPG-A · Synthetic desk office');

    $displays = dpgDisplays();
    expect($displays)->toHaveCount(1)
        ->and($displays[0]->name)->toBe('Desk 1, left')
        ->and($displays[0]->walk_in_point_id)->toBe($this->point)
        ->and($displays[0]->code_sha256)->toBe(hash('sha256', str_replace('-', '', $code)));

    // The audit names the display and the location, never the code.
    $data = dpgOwner(fn () => (string) DB::scalar("SELECT data::text FROM audit.events WHERE action = 'desk_display.registered'"));
    expect(str_contains($data, $code) || str_contains($data, str_replace('-', '', $code)) || str_contains($data, $displays[0]->code_sha256))->toBeFalse();

    $page->call('hideCode')->assertDontSee($code);
    expect($page->get('enrolmentCode'))->toBeNull();

    // A new page never shows it again.
    Livewire::test(DeskDisplaysPage::class)->assertDontSee($code)->assertSee('Desk 1, left');
});

it('refuses a wrong code, and offers only active walk-in locations', function () {
    $this->actingAs($this->admin);

    $page = Livewire::test(DeskDisplaysPage::class)
        ->callAction('register', ['walk_in_point_id' => $this->point, 'name' => 'Desk 1', 'step_up_code' => dpgWrong($this->admin)]);

    expect(dpgNotices())->toBe(['That code is not right. Try the newest code.'])
        ->and($page->get('enrolmentCode'))->toBeNull()
        ->and(dpgDisplays())->toBe([])
        ->and(dpgEvents($this->admin))->toBe(['auth.step_up_failed']);

    Livewire::test(DeskDisplaysPage::class)
        ->callAction('register', ['walk_in_point_id' => $this->closed, 'name' => 'Desk 9', 'step_up_code' => dpgCode($this->admin)])
        ->assertHasActionErrors(['walk_in_point_id']);
    expect(dpgDisplays())->toBe([]);
});

it('shows an enrolled display, then retires it with a fresh code', function () {
    $this->actingAs($this->admin);
    $page = Livewire::test(DeskDisplaysPage::class)
        ->callAction('register', ['walk_in_point_id' => $this->point, 'name' => 'Desk 2', 'step_up_code' => dpgCode($this->admin)]);
    dpgEnrol((string) $page->get('enrolmentCode'));
    $id = dpgOwner(fn () => (string) DB::scalar('SELECT id FROM intake.desk_displays'));

    Livewire::test(DeskDisplaysPage::class)
        ->assertSee('Enrolled')
        ->assertTableActionVisible('retire', $id)
        ->callTableAction('retire', $id, ['step_up_code' => dpgCode($this->admin)])
        ->assertHasNoTableActionErrors()
        ->assertSee('Retired')
        ->assertTableActionHidden('retire', $id);

    expect(dpgDisplays()[0]->retired)->toBeTrue()
        ->and(dpgEvents($this->admin))->toBe(['auth.step_up', 'desk_display.registered', 'auth.step_up', 'desk_display.retired']);
});
