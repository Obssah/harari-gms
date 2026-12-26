<?php

use App\Filament\Pages\CasePage;
use App\Models\StaffUser;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The triage panel at the top of the case page's Overview tab (screen C06;
| issue #1185): what triage decides, each with its value and the button
| that opens the existing dialog, and the triage decisions. Fixtures by the
| test superuser; the site as gms_staff, so RLS and the rules apply.
| Synthetic staff, offices and cases only.
*/

/** A staff member who can sign in, with one role in force in $office. */
function tpnStaff(string $email, string $role, string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-tpn';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, 'office', ?, ?, ?)",
        [$user->id, $role, $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$user->id, $office]);

    return $user;
}

/** A case in $state in $office, accepted by $officer when one is given. */
function tpnCase(string $reference, string $state, string $office, ?StaffUser $officer = null): string
{
    $id = test()->case($reference, $office);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update('UPDATE cases.cases SET state = ? WHERE id = ?', [$state, $id]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    if ($officer !== null) {
        DB::update('UPDATE cases.assignments SET ended_at = clock_timestamp() WHERE case_id = ? AND ended_at IS NULL', [$id]);
        DB::insert(
            'INSERT INTO cases.assignments (case_id, office_id, officer_id, accepted_at) VALUES (?, ?, ?, clock_timestamp())',
            [$id, $office, $officer->id],
        );
    }

    return $id;
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Tpn');
    $this->approver = $this->staff('Approver Tpn');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-TPN-A', 'Synthetic Office Tpn A') RETURNING id");
    $this->triage = tpnStaff('triage.tpn@gms.invalid', 'triage_officer', $this->office);
    $this->officer = tpnStaff('officer.tpn@gms.invalid', 'case_officer', $this->office);

    $this->registered = tpnCase('GMS-2019-118501', 'registered', $this->office);
    $this->inTriage = tpnCase('GMS-2019-118502', 'triage', $this->office);
    $this->open = tpnCase('GMS-2019-118503', 'investigation', $this->office, $this->officer);

    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('shows what triage decides, with the button for each, while the case is in triage', function () {
    $this->actingAs($this->triage);
    $page = Livewire::test(CasePage::class, ['case' => $this->inTriage]);
    $panel = $page->instance()->triage();

    expect($panel)->not->toBeNull()
        ->and(array_column($panel['fields'], 'label'))->toBe(['Category', 'Lead office', 'Priority', 'Sensitivity'])
        ->and($panel['fields'][0]['value'])->toBe('Not chosen yet')
        ->and($panel['fields'][0]['action'])->toBe(['name' => 'category', 'label' => 'Set the category'])
        ->and($panel['fields'][1]['value'])->toBe('Synthetic Office Tpn A')
        ->and($panel['fields'][1]['action'])->toBeNull()
        ->and($panel['fields'][2]['value'])->toBe('Normal')
        ->and($panel['fields'][2]['action'])->toBe(['name' => 'urgent', 'label' => 'Mark urgent'])
        ->and(array_column($panel['decisions'], 'name'))->toBe(['route_case', 'redirect', 'not_accept', 'not_accept'])
        ->and(array_column($panel['decisions'], 'label'))->toBe(['Route to an office', 'Redirect the citizen', 'Do not accept', 'Not a real grievance (spam)'])
        ->and(array_column($panel['decisions'], 'arguments'))->toBe([[], [], [], ['reason' => 'abusive']]);

    // Each button is in the page, before the first section it sums up.
    $page->assertSeeInOrder(['Triage', 'Category', 'Not chosen yet', 'Set the category', 'Priority', 'Normal', 'Mark urgent', 'Route to an office', 'Redirect the citizen', 'Do not accept', 'Not a real grievance (spam)', 'Where the case is']);
    $html = html_entity_decode($page->html(), ENT_QUOTES);
    expect($html)->toContain("mountAction('category')")
        ->toContain("mountAction('not_accept', JSON.parse('{\\u0022reason\\u0022:\\u0022abusive\\u0022}'))")
        ->toContain("mountAction('route_case', {})");
});

it('starts triage from the panel while the case is registered', function () {
    $this->actingAs($this->triage);
    $panel = Livewire::test(CasePage::class, ['case' => $this->registered])->instance()->triage();

    expect($panel)->not->toBeNull()
        ->and(array_column($panel['decisions'], 'name'))->toContain('start_triage')
        ->and($panel['decisions'][0]['name'])->toBe('start_triage')
        ->and($panel['decisions'][0]['color'])->toBe('primary');
});

it('opens Do not accept with spam chosen, and only a reason of its own', function () {
    $this->actingAs($this->triage);

    Livewire::test(CasePage::class, ['case' => $this->inTriage])
        ->mountAction('not_accept', ['reason' => 'abusive'])
        ->assertActionDataSet(['reason' => 'abusive']);
    Livewire::test(CasePage::class, ['case' => $this->inTriage])
        ->mountAction('not_accept', ['reason' => 'made_up'])
        ->assertActionDataSet(['reason' => null]);
    Livewire::test(CasePage::class, ['case' => $this->inTriage])
        ->mountAction('not_accept')
        ->assertActionDataSet(['reason' => null]);
});

it('has no triage panel once the case is past triage', function () {
    $this->actingAs($this->officer);
    $page = Livewire::test(CasePage::class, ['case' => $this->open]);

    expect($page->instance()->triage())->toBeNull();
    $page->assertDontSee('Not a real grievance (spam)')->assertDontSee('console-case-triage', false);
});
