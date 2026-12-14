<?php

use App\Actions\Intake\DeskCategories;
use App\Actions\Intake\RegisterAssistedCase;
use App\Domain\Intake\FilingParty;
use App\Domain\Intake\Submission;
use App\Filament\Pages\DeskFilingPage;
use App\Models\StaffUser;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The office and official the citizen names at the desk (screen C14 with
| A09; ADR-0035 part c2; issue #952; Q278): optional, from the officials
| listed for filers, recorded as the case's first party, counted as the
| citizen's, with the clerk in the audit. Synthetic staff, offices,
| officials and complaints; the site runs as gms_staff.
*/

/** A staff member who can sign in, with $role in $office, in force since 2020. */
function dpyStaff(string $email, string $role, string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-dpy';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by, valid_from) VALUES (?, ?, 'office', ?, ?, ?, '2020-01-01 00:00:00+00')",
        [$user->id, $role, $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$user->id, $office]);

    return $user->refresh();
}

/** @param array<string, mixed> $overrides */
function dpyForm(array $overrides = []): array
{
    return array_merge([
        'office_id' => test()->desk,
        'channel' => 'assisted',
        'free_notice' => true,
        'locale' => 'am',
        'description' => 'Synthetic complaint taken at the desk: the licensing clerk asked for a payment.',
        'description_language' => 'am',
        'identity' => 'anonymous',
        'pin' => '492107',
        'pin_again' => '492107',
    ], $overrides);
}

/** The parties of the newest case, and who the audit says added them, read as the owner. */
function dpyParties(): array
{
    DB::statement('RESET ROLE');
    try {
        return array_map(fn (object $r): array => (array) $r, DB::select(
            "SELECT p.office_id, p.official_id, p.official_hint, p.added_by_citizen, e.actor_kind, e.actor_ref::text AS actor_ref
             FROM cases.case_parties p
             JOIN audit.events e ON e.case_id = p.case_id AND e.action = 'case.party_added'
             WHERE p.case_id = (SELECT id FROM cases.cases ORDER BY created_at DESC LIMIT 1)",
        ));
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Dpy');
    $this->approver = $this->staff('Approver Dpy');
    $this->desk = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-DPY-D', 'Synthetic Desk Office Dpy') RETURNING id");
    $this->about = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-DPY-L', 'Synthetic Licensing Office Dpy') RETURNING id");
    $unit = DB::scalar("INSERT INTO directory.units (office_id, code, name) VALUES (?, 'U-1', 'Synthetic unit') RETURNING id", [$this->about]);
    $head = DB::scalar("INSERT INTO directory.positions (unit_id, code, title, rank) VALUES (?, 'HEAD', 'Head of licensing', 9) RETURNING id", [$unit]);
    $clerk = DB::scalar("INSERT INTO directory.positions (unit_id, code, title, rank) VALUES (?, 'CLERK', 'Licensing clerk', 2) RETURNING id", [$unit]);
    $this->head = (string) DB::scalar("INSERT INTO directory.officials (position_id, display_name, shown_to_citizens) VALUES (?, 'Synthetic Head Dpy', true) RETURNING id", [$head]);
    $this->listed = (string) DB::scalar("INSERT INTO directory.officials (position_id, display_name, shown_to_citizens) VALUES (?, 'Synthetic Clerk Dpy', true) RETURNING id", [$clerk]);
    $this->unlisted = (string) DB::scalar("INSERT INTO directory.officials (position_id, display_name) VALUES (?, 'Synthetic Unlisted Dpy') RETURNING id", [$clerk]);
    $this->intake = dpyStaff('clerk.dpy@gms.invalid', 'intake_clerk', $this->desk);

    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->intake);
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('offers only the listed officials of the office chosen, the most senior first', function () {
    expect(app(DeskCategories::class)->listedOfficials($this->intake, $this->about))->toBe([
        $this->head => 'Synthetic Head Dpy · Head of licensing',
        $this->listed => 'Synthetic Clerk Dpy · Licensing clerk',
    ])->and(app(DeskCategories::class)->listedOfficials($this->intake, $this->desk))->toBe([]);

    Livewire::test(DeskFilingPage::class)->mountAction('file')
        ->assertFormFieldHidden('party_official_id')->assertFormFieldHidden('party_hint')
        ->fillForm(['party_office_id' => $this->about])
        ->assertFormFieldVisible('party_official_id')->assertFormFieldVisible('party_hint')
        ->fillForm(['party_official_id' => $this->listed])
        ->assertFormFieldHidden('party_hint');
});

it('files the official the citizen named as the case first party, the citizen\'s, with the clerk audited', function () {
    Livewire::test(DeskFilingPage::class)->callAction('file', data: dpyForm(['party_office_id' => $this->about, 'party_official_id' => $this->listed]))
        ->assertHasNoActionErrors();

    expect(dpyParties())->toBe([[
        'office_id' => $this->about, 'official_id' => $this->listed, 'official_hint' => null,
        'added_by_citizen' => true, 'actor_kind' => 'staff', 'actor_ref' => $this->intake->id,
    ]]);
});

it('files the office with the citizen\'s note when they do not know the name, and nothing without an office', function () {
    Livewire::test(DeskFilingPage::class)->callAction('file', data: dpyForm(['party_office_id' => $this->about, 'party_hint' => 'The man at window 3.']))
        ->assertHasNoActionErrors();
    expect(dpyParties())->toHaveCount(1)->and(dpyParties()[0])->toMatchArray(['official_id' => null, 'official_hint' => 'The man at window 3.']);

    Livewire::test(DeskFilingPage::class)->callAction('file', data: dpyForm())->assertHasNoActionErrors();
    expect(dpyParties())->toBe([]);
});

it('files nothing when the official is not listed, and says why', function () {
    DB::statement('RESET ROLE');
    $before = (int) DB::scalar('SELECT count(*) FROM cases.cases');
    DB::statement('SET ROLE gms_staff');

    Livewire::test(DeskFilingPage::class)->callAction('file', data: dpyForm(['party_office_id' => $this->about, 'party_official_id' => $this->unlisted]))
        ->assertHasActionErrors(['party_official_id']);

    DB::statement('RESET ROLE');
    expect((int) DB::scalar('SELECT count(*) FROM cases.cases'))->toBe($before);
    DB::statement('SET ROLE gms_staff');
});

it('says so in plain words when the database refuses the official, and files nothing', function () {
    $submission = new Submission(
        channel: 'assisted', locale: 'en', description: 'Synthetic: the cashier asked for money to stamp the form.',
        descriptionLanguage: 'en', atDesk: true, party: new FilingParty($this->about, $this->unlisted),
    );
    DB::statement('SAVEPOINT dpy_desk');
    try {
        expect(fn () => app(RegisterAssistedCase::class)->handle($this->intake, $submission, '492107', $this->desk, true))
            ->toThrow(InvalidArgumentException::class, 'The office or official the citizen named is not on the list for filers. Nothing was filed.');
    } finally {
        DB::statement('ROLLBACK TO SAVEPOINT dpy_desk');
    }
});
