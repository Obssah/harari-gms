<?php

use App\Filament\Pages\UserGuidePage;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The user guide (issue #1248), in both consoles: open to every member of
| staff who has signed in, the person's own chapters after "Getting
| started", and one chapter at a time with its tasks, steps and pictures.
| Synthetic staff only; the site itself as gms_staff.
*/

const UGP_OFFICE = '00000000-0000-7000-8000-000000001248';

/** A staff member who can sign in, with $role (if any) in force in UGP_OFFICE. */
function ugpStaff(string $email, ?string $role): StaffUser
{
    $user = new StaffUser(['name' => 'Hanan '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-ugp';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    if ($role !== null) {
        DB::insert(
            "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, 'office', ?, ?, ?)",
            [$user->id, $role, UGP_OFFICE, test()->granter, test()->approver],
        );
        DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$user->id, UGP_OFFICE]);
    }

    return $user->refresh();
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Ugp');
    $this->approver = $this->staff('Approver Ugp');
    $this->officer = ugpStaff('officer.ugp@gms.invalid', 'case_officer');
    $this->auditor = ugpStaff('auditor.ugp@gms.invalid', 'auditor');
    $this->nobody = ugpStaff('nobody.ugp@gms.invalid', null);

    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('opens in the staff console to every member of staff who has signed in, and is in the menu', function (string $who) {
    StaffSession::start(session()->driver());

    $this->actingAs($this->{$who})->get('/guide')->assertOk()->assertSee('New to the console? Start here');
    $this->get('/')->assertOk()->assertSee('User guide');
})->with(['officer', 'auditor', 'nobody']);

it('opens in the admin console too, for those the admin panel admits', function () {
    StaffSession::start(session()->driver());
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $this->actingAs($this->auditor)->get('/admin/guide')->assertOk()->assertSee('Guides for your roles')->assertSee('Auditor: the audit log');
    expect(Filament::getPanel('admin')->getPages())->toContain(UserGuidePage::class)
        ->and(Filament::getPanel('staff')->getPages())->toContain(UserGuidePage::class);
});

it('puts getting started first, then the person\'s own chapters, then every other role', function () {
    $this->actingAs($this->officer);

    Livewire::test(UserGuidePage::class)
        ->assertSeeInOrder(['New to the console? Start here', 'Case officer', 'Getting started', 'Read this first', 'Guides for your roles', 'Case officer: handling a case', 'Every other role', 'Case work', 'Intake clerk: filing at the desk', 'Administration', 'Administrator: accounts and settings']);
});

it('tells someone with no role to ask for one, and lists every chapter', function () {
    $this->actingAs($this->nobody);

    Livewire::test(UserGuidePage::class)
        ->assertSee('No role is given to you yet.')
        ->assertDontSee('Guides for your roles')
        ->assertSee('All guides')
        ->assertSee('Case officer: handling a case');
});

it('opens a chapter with its tasks, numbered steps, bold button names and pictures, and the chapters around it', function () {
    $this->actingAs($this->officer);

    $page = Livewire::withQueryParams(['chapter' => 'case-officer'])->test(UserGuidePage::class)
        ->assertSee('Case officer: handling a case')
        ->assertSeeInOrder(['In this chapter', 'See your work', 'Propose a decision'])
        ->assertSeeHtml('<strong>Propose a resolution</strong>')
        ->assertSeeHtml('data-guide-shot="propose"')
        ->assertSeeHtml('alt="The Propose a resolution dialog');

    // The contents order for a case officer: getting started, then their chapter, then the others.
    $page->assertSeeHtml('rel="prev"')->assertSee('Getting started')->assertSeeHtml('rel="next"')->assertSee('Intake clerk: filing at the desk');
});

it('says so when a chapter does not exist, and shows the contents', function () {
    $this->actingAs($this->officer);

    Livewire::withQueryParams(['chapter' => 'no-such-chapter'])->test(UserGuidePage::class)
        ->assertSee('There is no such chapter.')
        ->assertSee('Guides for your roles');
});
