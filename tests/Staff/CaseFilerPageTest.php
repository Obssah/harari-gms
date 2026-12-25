<?php

use App\Filament\Pages\CasePage;
use App\Models\StaffUser;
use App\Support\Crypto\FieldCipher;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C05 case page: who filed an identified case, for the officer on it
| (issue #536), over ShowIdentifiedFiler (#382, domain model §4.1, Q150).
| Fixtures by the test superuser; the site itself as gms_staff, so RLS
| and the rules apply. Synthetic staff, offices, people and numbers only.
*/

const SIF_PHONE = '+251911000536';

/** What the show_filer modal on $page says, as the officer opens it. */
function sifModal(Testable $page): string
{
    $html = '';
    $page->assertActionExists('show_filer', function (Action $action) use (&$html): bool {
        $content = $action->getModalContent();
        $html = $content instanceof View ? $content->render() : '';

        return true;
    });

    return $html;
}

/** A staff member who can sign in, with one role in force in $office. */
function sifStaff(string $email, string $role, string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-sif';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, 'office', ?, ?, ?)",
        [$user->id, $role, $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$user->id, $office]);

    return $user->refresh();
}

/** A phone account, with a name if given. */
function sifAccount(?string $name): string
{
    $fields = app(FieldCipher::class);

    return (string) DB::scalar(
        "INSERT INTO identity.citizen_accounts (kind, phone_lookup, phone_enc, display_name_enc, preferred_locale)
         VALUES ('phone', ?, ?, ?, 'am') RETURNING id",
        [
            'local:v1:'.bin2hex(random_bytes(32)),
            $fields->encrypt(SIF_PHONE, 'identity.citizen_accounts.phone_enc'),
            $name === null ? null : $fields->encrypt($name, 'identity.citizen_accounts.display_name_enc'),
        ],
    );
}

/** A case in investigation in $office, filed in $mode by $account, on an open assignment to $officer. */
function sifCase(string $reference, string $office, string $mode, ?string $account, StaffUser $officer): string
{
    $id = test()->case($reference, $office);
    DB::statement('ALTER TABLE cases.cases DISABLE TRIGGER guard_identity');
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET identity_mode = ?, filer_ref = ?, state = 'investigation' WHERE id = ?", [$mode, $account, $id]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    DB::statement('ALTER TABLE cases.cases ENABLE TRIGGER guard_identity');
    sifAssign($id, $office, $officer);

    return $id;
}

/** Gives the case to $officer on a new open assignment, ending any other. */
function sifAssign(string $case, string $office, StaffUser $officer): void
{
    DB::update('UPDATE cases.assignments SET ended_at = clock_timestamp() WHERE case_id = ? AND ended_at IS NULL', [$case]);
    DB::insert(
        'INSERT INTO cases.assignments (case_id, office_id, officer_id, accepted_at) VALUES (?, ?, ?, clock_timestamp())',
        [$case, $office, $officer->id],
    );
}

/** Reads or writes as the test superuser, then goes back to gms_staff. */
function sifAsOwner(Closure $read): mixed
{
    DB::statement('RESET ROLE');
    try {
        return $read();
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/** How often the filer of $case was shown. */
function sifViews(string $case): int
{
    return sifAsOwner(fn () => (int) DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'identified_filer.viewed' AND case_id = ?", [$case]));
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Sif');
    $this->approver = $this->staff('Approver Sif');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-SIF-A', 'Synthetic Office Sif') RETURNING id");
    $this->officer = sifStaff('officer.sif@gms.invalid', 'case_officer', $this->office);
    $this->colleague = sifStaff('colleague.sif@gms.invalid', 'case_officer', $this->office);
    $this->supervisor = sifStaff('supervisor.sif@gms.invalid', 'supervisor', $this->office);

    $this->case = sifCase('GMS-2019-536001', $this->office, 'identified', sifAccount('Synthetic Filer Sif'), $this->officer);
    $this->nameless = sifCase('GMS-2019-536002', $this->office, 'identified', sifAccount(null), $this->officer);
    $this->anonymous = sifCase('GMS-2019-536003', $this->office, 'anonymous', null, $this->officer);
    $this->confidential = sifCase('GMS-2019-536005', $this->office, 'confidential', null, $this->officer);
    $this->supervised = sifCase('GMS-2019-536004', $this->office, 'identified', sifAccount('Synthetic Other Sif'), $this->supervisor);

    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('shows the officer on an identified case who filed it, and audits each look', function () {
    $this->actingAs($this->officer);
    $page = Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionVisible('show_filer')
        ->assertActionExists('show_filer', fn (Action $action): bool => $action->getModalHeading() === 'Who filed this case'
            && $action->getModalDescription() === 'Only the officer on the case sees who filed it. Each time you open this, the audit log records it, without the number or the name.')
        ->assertDontSee(SIF_PHONE)
        ->assertDontSee('Synthetic Filer Sif');
    expect(sifViews($this->case))->toBe(0);

    $html = sifModal($page);
    expect($html)->toContain('Synthetic Filer Sif')
        ->and($html)->toContain(SIF_PHONE)
        ->and($html)->toContain('>Name</dt>')
        ->and($html)->toContain('>Phone</dt>')
        ->and(strpos($html, '>Name</dt>'))->toBeLessThan(strpos($html, 'Synthetic Filer Sif'))
        ->and(strpos($html, 'Synthetic Filer Sif'))->toBeLessThan(strpos($html, '>Phone</dt>'))
        ->and(strpos($html, '>Phone</dt>'))->toBeLessThan(strpos($html, SIF_PHONE))
        ->and($html)->not->toContain('No name given')
        ->and(sifViews($this->case))->toBe(1);

    sifModal($page);
    expect(sifViews($this->case))->toBe(2);
});

it('says when the filer gave no name', function () {
    $this->actingAs($this->officer);
    $html = sifModal(Livewire::test(CasePage::class, ['case' => $this->nameless]));
    expect($html)->toContain('No name given')
        ->and($html)->toContain(SIF_PHONE)
        ->and(strpos($html, 'No name given'))->toBeLessThan(strpos($html, SIF_PHONE));
});

it('marks a number that nobody proved, and one an SMS code proved', function () {
    $this->actingAs($this->officer);

    $html = sifModal(Livewire::test(CasePage::class, ['case' => $this->case]));
    expect($html)->toContain('data-filer-phone="unproved"')
        ->and($html)->toContain('Number not proved')
        ->and($html)->toContain('No SMS code has proved that it is theirs, so it may belong to someone else.')
        ->and($html)->not->toContain('Number proved by SMS code')
        ->and(strpos($html, SIF_PHONE))->toBeLessThan(strpos($html, 'Number not proved'));

    sifAsOwner(fn () => DB::update(
        'UPDATE identity.citizen_accounts SET phone_verified_at = clock_timestamp() WHERE id = (SELECT filer_ref FROM cases.cases WHERE id = ?)',
        [$this->case],
    ));

    $html = sifModal(Livewire::test(CasePage::class, ['case' => $this->case]));
    expect($html)->toContain('data-filer-phone="proved"')
        ->and($html)->toContain('Number proved by SMS code')
        ->and($html)->not->toContain('Number not proved')
        ->and($html)->not->toContain('it may belong to someone else');
});

it('offers no filer to anyone but the officer on an identified case', function () {
    $this->actingAs($this->officer);
    Livewire::test(CasePage::class, ['case' => $this->anonymous])->assertActionHidden('show_filer');
    Livewire::test(CasePage::class, ['case' => $this->confidential])->assertActionHidden('show_filer');

    $this->actingAs($this->colleague);
    Livewire::test(CasePage::class, ['case' => $this->case])->assertActionHidden('show_filer');

    $this->actingAs($this->supervisor);
    Livewire::test(CasePage::class, ['case' => $this->case])->assertActionHidden('show_filer');
    Livewire::test(CasePage::class, ['case' => $this->supervised])->assertActionHidden('show_filer');

    expect(sifViews($this->case) + sifViews($this->supervised))->toBe(0);
});

it('shows no filer once the case was handed to another officer', function () {
    $this->actingAs($this->officer);
    $page = Livewire::test(CasePage::class, ['case' => $this->case]);
    sifAsOwner(fn () => sifAssign($this->case, $this->office, $this->colleague));

    $html = sifModal($page);
    expect($html)->toContain('You are no longer the officer on this case, so you do not see who filed it.')
        ->and($html)->not->toContain(SIF_PHONE)
        ->and($html)->not->toContain('Synthetic Filer Sif');
    Livewire::test(CasePage::class, ['case' => $this->case])->assertActionHidden('show_filer');
    expect(sifViews($this->case))->toBe(0);
});
