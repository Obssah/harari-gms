<?php

use App\Actions\Access\RequestRole;
use App\Filament\Admin\Pages\AdminHome;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The admin home (issue #1155): what waits for a decision under the
| two-person rule, the one-administrator warning (Q301), and a card for
| each part of the system the person's admin roles open. Fixtures by the
| test superuser; the site itself as gms_staff. Synthetic people only.
*/

const AHM_REASON = 'Synthetic: joins the complaints desk of the office.';

/** Runs $callback as the test superuser, then goes back to gms_staff. */
function ahmOwner(Closure $callback): mixed
{
    DB::statement('RESET ROLE');
    try {
        return $callback();
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/** A staff member with MFA set up and, if given, $role in force; a translator's for Amharic. */
function ahmStaff(string $email, ?string $role): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-ahm';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    if ($role !== null) {
        $locale = $role === 'translator' ? 'am' : null;
        DB::insert(
            'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_locale, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
            [$user->id, $role, $locale === null ? 'region' : 'locale', $locale, test()->granter, test()->approver],
        );
    }

    return $user->refresh();
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Ahm');
    $this->approver = $this->staff('Approver Ahm');
    $this->admin = ahmStaff('admin.ahm@gms.invalid', 'administrator');
    $this->clerk = ahmStaff('clerk.ahm@gms.invalid', null);
    $this->auditor = ahmStaff('auditor.ahm@gms.invalid', 'auditor');
    $this->translator = ahmStaff('translator.ahm@gms.invalid', 'translator');
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('is the start page of the admin console, served to those the panel admits and refused to the rest', function (string $who, int $status, ?string $text) {
    StaffSession::start(session()->driver());

    $response = $this->actingAs($this->{$who})->get('/admin')->assertStatus($status);
    if ($text !== null) {
        $response->assertSee($text)->assertSee('Staff console');
    }

    expect(Filament::getPanel('admin')->getPages())->toContain(AdminHome::class)
        ->and(Filament::getPanel('admin')->getWidgets())->toBe([]);
})->with([
    'an administrator' => ['admin', 200, 'Waiting for a decision'],
    'an auditor' => ['auditor', 200, 'Audit chain'],
    'someone with no admin role' => ['clerk', 403, null],
]);

it('warns an administrator who is the only one, as no request can be decided then', function () {
    $this->actingAs($this->admin);

    Livewire::test(AdminHome::class)
        ->assertSee('Administrator')
        ->assertSee('Only one administrator is active')
        ->assertSee('Staff')
        ->assertSee('Outside channels')
        ->assertSee('System health')
        ->assertSee('Features and AI')
        ->assertDontSee('Audit chain');

    ahmOwner(fn (): StaffUser => ahmStaff('second.ahm@gms.invalid', 'administrator'));

    Livewire::test(AdminHome::class)->assertDontSee('Only one administrator is active');
});

it('tells the administrator who asked for a role that it waits for another, and the other that it is theirs to decide', function () {
    $second = ahmOwner(fn (): StaffUser => ahmStaff('second.ahm@gms.invalid', 'administrator'));
    $this->stepUp($this->admin->id, RequestRole::STEP_UP_ACTION, null);
    app(RequestRole::class)->handle($this->admin, $this->clerk->id, 'auditor', 'region', null, null, AHM_REASON);

    $this->actingAs($this->admin);
    Livewire::test(AdminHome::class)
        ->assertSeeInOrder(['Role requests', '0 for you to decide', '1 yours, waiting for another administrator', 'New staff accounts'])
        ->assertDontSee('Only one administrator is active');

    $this->actingAs($second);
    Livewire::test(AdminHome::class)
        ->assertSeeInOrder(['Role requests', '1 for you to decide', 'New staff accounts'])
        ->assertSeeHtml('console-stat console-home-tile-link console-stat-alert');
});

it('shows an auditor the audit chain and nothing an administrator decides', function () {
    $this->actingAs($this->auditor);

    Livewire::test(AdminHome::class)
        ->assertSee('Auditor')
        ->assertSee('Audit chain')
        ->assertSee('Not checked yet')
        ->assertDontSee('Waiting for a decision')
        ->assertDontSee('Only one administrator is active')
        ->assertDontSee('checks passing')
        ->assertDontSee('checks need attention');
});

it('shows a translator how far each language is translated', function () {
    $this->actingAs($this->translator);

    Livewire::test(AdminHome::class)
        ->assertSee('Translator')
        ->assertSee('Translations')
        ->assertSee('አማርኛ')
        ->assertSee('Afaan Oromoo')
        ->assertSee('approved')
        ->assertDontSee('Waiting for a decision')
        ->assertDontSee('Audit chain');
});

it('groups the admin menu as the Gate D prototype does', function () {
    expect(Filament::getPanel('admin')->getNavigationGroups())->toBe(['Organisation', 'Case configuration', 'Content & channels', 'Platform', 'Assurance', 'Switch']);
});

it('splits the open requests into those the person may decide and those that wait for another administrator', function () {
    $open = fn (string $by, ?string $for = null): array => ['requested_by' => $by, 'decision' => null, 'staff_user_id' => $for ?? 'x'];
    $done = ['requested_by' => 'b', 'decision' => 'approved', 'staff_user_id' => 'x'];

    $decisions = AdminHome::decisions('me', [$open('me'), $open('b'), $open('b', 'me'), $done], [$open('b'), $open('c')], [$open('me')]);

    expect(array_map(fn (array $row): array => [$row['mine'], $row['others']], $decisions['rows']))->toBe([[1, 2], [2, 0], [0, 1]])
        ->and($decisions['total'])->toBe(3);
});
