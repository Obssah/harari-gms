<?php

use App\Filament\Pages\CasePage;
use App\Models\StaffUser;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;
use Tests\HtmlSafety;

/*
| Stored text never turns into markup or a link in the staff console (issue
| #1052; ASVS 5.0 V1.2, V3.2). What a citizen writes reaches staff: a
| message with script, event handlers, a javascript: address and Blade
| braces is shown as text on the case page, and so is the same text in a
| staff message and an internal note. Synthetic staff, cases and texts.
*/

/** A case officer of $office who can sign in. */
function spcOfficer(string $office, string $granter, string $approver): StaffUser
{
    $user = new StaffUser(['name' => 'Staff officer.spc', 'email' => 'officer.spc@gms.invalid']);
    $user->password_hash = 'synthetic-password-spc';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, 'case_officer', 'office', ?, ?, ?)",
        [$user->id, $office, $granter, $approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$user->id, $office]);

    return $user;
}

beforeEach(function () {
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-SPC-A', 'Synthetic Office Spc') RETURNING id");
    $this->officer = spcOfficer($this->office, $this->staff('Granter Spc'), $this->staff('Approver Spc'));

    $this->case = $this->case('GMS-2019-105201', $this->office);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'investigation' WHERE id = ?", [$this->case]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    DB::select("SELECT messaging.append(c, 'citizen', NULL, NULL, ?, 'en', NULL) FROM cases.cases c WHERE c.id = ?", [HtmlSafety::PAYLOAD, $this->case]);

    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('shows a citizen\'s, a staff message\'s and a note\'s text on the case page as text, never as markup or a link', function () {
    $this->actingAs($this->officer);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('post_message', data: ['body' => HtmlSafety::PAYLOAD, 'language' => 'en'])->assertHasNoActionErrors()
        ->callAction('note', data: ['body' => HtmlSafety::PAYLOAD, 'language' => 'en'])->assertHasNoActionErrors();

    $html = Livewire::test(CasePage::class, ['case' => $this->case])->html();

    expect(HtmlSafety::problems($html))->toBe([])
        ->and(substr_count($html, e(HtmlSafety::PAYLOAD)))->toBeGreaterThanOrEqual(3);
});
