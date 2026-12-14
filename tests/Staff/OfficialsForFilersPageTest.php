<?php

use App\Filament\Admin\Pages\OfficialsForFilersPage;
use App\Models\StaffUser;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| D01, the officials filers may name (screen A09; ADR-0035; issue #946).
| Fixtures by the test superuser; the site itself as gms_staff. Synthetic
| offices and people only.
*/

function offStaff(string $email, ?string $role): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-off';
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

/** Runs $callback as the test superuser, then goes back to gms_staff. */
function offOwner(Closure $callback): mixed
{
    DB::statement('RESET ROLE');

    try {
        return $callback();
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

function offShown(string $official): bool
{
    return (bool) offOwner(fn () => DB::scalar('SELECT shown_to_citizens FROM directory.officials WHERE id = ?', [$official]));
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Off');
    $this->approver = $this->staff('Approver Off');
    $this->admin = offStaff('admin.off@gms.invalid', 'administrator');
    $this->owner = offStaff('owner.off@gms.invalid', 'content_owner');
    $office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-OFF-A', 'Synthetic revenue office') RETURNING id");
    $unit = (string) DB::scalar("INSERT INTO directory.units (office_id, code, name) VALUES (?, 'U-CASH', 'Synthetic cash unit') RETURNING id", [$office]);
    $post = (string) DB::scalar("INSERT INTO directory.positions (unit_id, code, title, rank) VALUES (?, 'P-CASH', 'Synthetic cashier', 3) RETURNING id", [$unit]);
    $this->cashier = (string) DB::scalar("INSERT INTO directory.officials (position_id, display_name) VALUES (?, 'Synthetic Cashier') RETURNING id", [$post]);
    $this->left = (string) DB::scalar("INSERT INTO directory.officials (position_id, display_name, active) VALUES (?, 'Synthetic Leaver', false) RETURNING id", [$post]);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    DB::statement('SET ROLE gms_staff');
});

it('lists every official, none offered at first, to administrators only', function () {
    $this->actingAs($this->admin);
    $rows = (new OfficialsForFilersPage)->rows();

    expect($rows[$this->cashier])->toMatchArray([
        'display_name' => 'Synthetic Cashier', 'place' => 'OFF-OFF-A / U-CASH / P-CASH · Synthetic cashier', 'active' => true, 'shown' => false,
    ])->and($rows[$this->left]['shown'])->toBeFalse();
    Livewire::test(OfficialsForFilersPage::class)->assertOk()->assertCanSeeTableRecords([$this->cashier, $this->left])
        ->assertTableActionVisible('show', $this->cashier)
        ->assertTableActionHidden('show', $this->left)
        ->assertTableActionHidden('hide', $this->cashier);

    $this->actingAs($this->owner);
    expect(OfficialsForFilersPage::canAccess())->toBeFalse();
    Livewire::test(OfficialsForFilersPage::class)->assertForbidden();
});

it('offers an official to filers with a fresh code, and stops with none', function () {
    $this->actingAs($this->admin);

    Livewire::test(OfficialsForFilersPage::class)
        ->callTableAction('show', $this->cashier, ['step_up_code' => '000000'])
        ->assertNotified('That code is not right. Try the newest code.');
    expect(offShown($this->cashier))->toBeFalse();

    Livewire::test(OfficialsForFilersPage::class)
        ->callTableAction('show', $this->cashier, ['step_up_code' => (new Google2FA)->getCurrentOtp((string) $this->admin->getAppAuthenticationSecret())])
        ->assertHasNoTableActionErrors()
        ->assertNotified('Saved');
    expect(offShown($this->cashier))->toBeTrue();

    Livewire::test(OfficialsForFilersPage::class)
        ->assertTableActionHidden('show', $this->cashier)
        ->callTableAction('hide', $this->cashier)
        ->assertNotified('Saved');
    expect(offShown($this->cashier))->toBeFalse()
        ->and(offOwner(fn () => DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'directory.official_shown' AND actor_ref = ?", [$this->admin->id])))->toBe(2);
});
