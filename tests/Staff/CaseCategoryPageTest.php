<?php

use App\Filament\Pages\CasePage;
use App\Models\StaffUser;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C05 case page: setting and changing the category (T3; issue #1165;
| Q306), over SetCategory and ListCategoryChanges. Fixtures by the test
| superuser; the site itself as gms_staff, so RLS and the role rules
| apply. Synthetic staff, offices, categories, cases and reasons only.
*/

/** A staff member who can sign in, with one role in force in $office (null: the region). */
function cgpStaff(string $email, string $role, ?string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-cgp';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$user->id, $role, $office === null ? 'region' : 'office', $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$user->id, $office]);

    return $user->refresh();
}

/** Runs $read as the test superuser and goes back to gms_staff. */
function cgpAsOwner(Closure $read): mixed
{
    DB::statement('RESET ROLE');
    try {
        return $read();
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Cgp');
    $this->approver = $this->staff('Approver Cgp');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CGP-A', 'Synthetic Office Cgp') RETURNING id");
    $this->water = (string) DB::scalar("INSERT INTO config.categories (key, name) VALUES ('cgp_water', 'Synthetic Water Cgp') RETURNING id");
    $this->roads = (string) DB::scalar("INSERT INTO config.categories (key, name) VALUES ('cgp_roads', 'Synthetic Roads Cgp') RETURNING id");
    $this->closed = (string) DB::scalar("INSERT INTO config.categories (key, name, active) VALUES ('cgp_closed', 'Synthetic Closed Cgp', false) RETURNING id");

    $this->triage = cgpStaff('triage.cgp@gms.invalid', 'triage_officer', null);
    $this->supervisor = cgpStaff('supervisor.cgp@gms.invalid', 'supervisor', $this->office);
    $this->officer = cgpStaff('officer.cgp@gms.invalid', 'case_officer', $this->office);

    $this->case = $this->case('GMS-2019-116502', $this->office);

    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('shows the category, and offers to set it to triage and supervisors only', function () {
    $this->actingAs($this->triage);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSeeInOrder(['What to see first', 'Category', 'Not chosen yet'])
        ->assertActionVisible('category')
        ->assertActionHasLabel('category', 'Set the category');

    $this->actingAs($this->supervisor);
    Livewire::test(CasePage::class, ['case' => $this->case])->assertActionVisible('category');

    $this->actingAs($this->officer);
    Livewire::test(CasePage::class, ['case' => $this->case])->assertActionHidden('category');
});

it('sets the first category without a reason and shows it at once, with the change', function () {
    $this->actingAs($this->triage);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('category', data: ['category' => $this->water, 'reason' => ''])
        ->assertHasNoActionErrors()
        ->assertNotified('Saved')
        ->assertSeeInOrder(['Category', 'Synthetic Water Cgp', 'Urgent'])
        ->assertSeeInOrder(['Category changes', 'Set to Synthetic Water Cgp', 'Staff triage.cgp@gms.invalid (Triage officer)'])
        ->assertActionHasLabel('category', 'Change the category');

    expect(cgpAsOwner(fn () => [
        DB::scalar('SELECT category_id FROM cases.cases WHERE id = ?', [$this->case]),
        DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'case.category_set' AND case_id = ? AND actor_ref = ?", [$this->case, $this->triage->id]),
    ]))->toEqual([$this->water, 1]);
});

it('asks a reason of 10 to 2000 characters to change the category', function () {
    cgpAsOwner(fn () => DB::update('UPDATE cases.cases SET category_id = ? WHERE id = ?', [$this->water, $this->case]));
    $this->actingAs($this->supervisor);

    $try = fn (string $reason) => Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('category', data: ['category' => $this->roads, 'reason' => $reason]);

    $try('')->assertHasActionErrors(['reason' => 'required']);
    $try('Too short')->assertHasActionErrors(['reason' => 'min']);
    $try(str_repeat('a', 2001))->assertHasActionErrors(['reason' => 'max']);
    $try('Synthetic: the filer writes about a road.')->assertHasNoActionErrors()->assertNotified('Saved')
        ->assertSeeInOrder(['Category changes', 'Synthetic Water Cgp changed to Synthetic Roads Cgp', 'Synthetic: the filer writes about a road.']);

    expect(cgpAsOwner(fn () => DB::scalar('SELECT category_id FROM cases.cases WHERE id = ?', [$this->case])))->toBe($this->roads);
});

it('offers only the categories the citizen site offers, without the one the case has', function () {
    cgpAsOwner(fn () => DB::update('UPDATE cases.cases SET category_id = ? WHERE id = ?', [$this->water, $this->case]));
    $this->actingAs($this->supervisor);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->mountAction('category')
        ->assertFormFieldExists('category', fn (Select $field): bool => isset($field->getOptions()[$this->roads])
            && ! isset($field->getOptions()[$this->water]) && ! isset($field->getOptions()[$this->closed]) && $field->isRequired())
        ->assertFormFieldExists('reason', fn (Textarea $field): bool => $field->isRequired());
});

it('offers no category change on a closed case', function () {
    cgpAsOwner(function (): void {
        DB::select("SELECT set_config('app.in_transition', 'on', true)");
        DB::update("UPDATE cases.cases SET state = 'closed', closure_reason = 'resolved', closed_at = now() WHERE id = ?", [$this->case]);
        DB::select("SELECT set_config('app.in_transition', 'off', true)");
    });
    $this->actingAs($this->triage);

    Livewire::test(CasePage::class, ['case' => $this->case])->assertActionHidden('category');
});
