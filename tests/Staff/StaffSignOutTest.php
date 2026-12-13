<?php

use App\Filament\Auth\SignOutResponse;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;

/*
| Signing out of either panel tells the browser to drop what it kept for
| the staff site: Clear-Site-Data with its cache, cookies and storage
| (ASVS V14.3.1; issue #749). One synthetic administrator, who may open
| both panels.
*/

function ssoAdministrator(): StaffUser
{
    $user = new StaffUser(['name' => 'Staff admin.sso', 'email' => 'admin.sso@gms.invalid']);
    $user->password_hash = 'synthetic-password-sso';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, 'administrator', 'region', ?, ?)",
        [$user->id, test()->staff('Granter Sso'), test()->staff('Approver Sso')],
    );

    return $user->refresh();
}

beforeEach(function () {
    $this->person = ssoAdministrator();
    StaffSession::start(session()->driver());
});

it('clears the cache, cookies and storage when a person signs out of either panel', function (string $panel) {
    $this->actingAs($this->person);
    $this->get($panel === 'staff' ? '/' : '/admin')->assertOk();

    $response = $this->post($panel === 'staff' ? '/logout' : '/admin/logout');

    $response->assertRedirect($panel === 'staff' ? '/login' : '/admin/login')
        ->assertHeader('Clear-Site-Data', '"cache", "cookies", "storage"');
    $this->assertGuest();
})->with(['staff', 'admin']);

it('names the three kinds of data as quoted strings, as the header requires', function () {
    expect(array_map('trim', explode(',', SignOutResponse::CLEAR_SITE_DATA)))->toBe(['"cache"', '"cookies"', '"storage"']);
});

it('sends no Clear-Site-Data on a page that is not a sign-out', function () {
    $this->actingAs($this->person);

    expect($this->get('/')->headers->has('Clear-Site-Data'))->toBeFalse();
});
