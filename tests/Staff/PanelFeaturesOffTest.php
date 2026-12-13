<?php

use App\Filament\Admin\Pages\HotlineNumbers;
use App\Filament\Pages\MyWorkPage;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;

/*
| Filament's own paths around the case scope stay shut (threat model §6.3,
| TM-5.2; issue #683). Global search, database notifications and
| broadcasts would each read or push data outside the GMS's own pages, so
| both panels turn them off by name, not only by having no resources
| today. Staff search on C04, which runs through the same scope
| (ADR-0005). The architecture side (no resource, relation manager or
| search provider in App) is in tests/Architecture/FilamentWritesTest.php
| and tests/Architecture/FilamentSearchTest.php. Synthetic staff only.
*/

/** A supervisor and administrator across the region, who can sign in. */
function pfoStaff(): StaffUser
{
    $user = new StaffUser(['name' => 'Staff pfo', 'email' => 'pfo@gms.invalid']);
    $user->password_hash = 'synthetic-password-pfo';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    [$granter, $approver] = [test()->staff('Granter Pfo'), test()->staff('Approver Pfo')];
    foreach (['supervisor', 'administrator'] as $role) {
        DB::insert(
            "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
            [$user->id, $role, $granter, $approver],
        );
    }
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, NULL)', [$user->id]);

    return $user->refresh();
}

it('turns off global search, database notifications and broadcasts in both panels', function (string $panel) {
    $p = Filament::getPanel($panel);

    expect($p->getGlobalSearchProvider())->toBeNull()
        ->and($p->hasDatabaseNotifications())->toBeFalse()
        ->and($p->hasBroadcasting())->toBeFalse()
        ->and($p->getResources())->toBe([]);

    Filament::setCurrentPanel($p);
    expect(Filament::isGlobalSearchEnabled())->toBeFalse();
})->with(['staff', 'admin']);

it('sends no global search field and no database notifications on a page of either panel', function (Closure $url, string $title) {
    $person = pfoStaff();
    StaffSession::start(session()->driver());
    $this->actingAs($person);

    $html = (string) $this->get($url())->assertOk()->getContent();

    expect($html)->toContain($title)
        ->not->toContain('global-search')
        ->not->toContain('database-notifications');
})->with([
    'staff: My work' => [fn (): string => MyWorkPage::getUrl(panel: 'staff'), 'My work'],
    'admin: hotline numbers' => [fn (): string => HotlineNumbers::getUrl(panel: 'admin'), 'Hotline'],
]);
