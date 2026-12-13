<?php

use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

/*
| No cookie the staff site writes is over 4096 bytes, name and value
| together, as browsers keep no longer cookie (ASVS V3.3; issue #809).
| The session itself is kept on the server (Redis; an array in tests), so
| the cookie holds only its encrypted id, whatever the session holds.
| Synthetic names and addresses only.
*/

/** @return array<string, int> each cookie's name => the bytes of its name and its value as sent */
function cszSizes(Response $response): array
{
    $sizes = [];
    foreach ($response->headers->getCookies() as $cookie) {
        $sizes[$cookie->getName()] = strlen($cookie->getName()) + strlen(rawurlencode((string) $cookie->getValue()));
    }

    return $sizes;
}

it('keeps the session on the server, never in a cookie', function () {
    expect(config('session.driver'))->not->toBe('cookie')
        ->and(env('SESSION_DRIVER', 'redis'))->not->toBe('cookie');
});

it('writes the session and CSRF cookies under 4096 bytes before sign-in', function () {
    $sizes = cszSizes($this->get('/login')->assertOk()->baseResponse);

    expect(array_keys($sizes))->toContain(config('session.cookie'), 'XSRF-TOKEN')
        ->and(max($sizes))->toBeLessThanOrEqual(4096);
});

it('writes them under 4096 bytes for a signed-in administrator, after a busy session', function () {
    $granter = $this->staff('Granter Csz');
    $approver = $this->staff('Approver Csz');
    $admin = new StaffUser(['name' => 'Synthetic Csz Administrator', 'email' => 'admin.csz@gms.invalid']);
    $admin->password_hash = 'synthetic-password-csz';
    $admin->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $admin->mfa_confirmed_at = now();
    $admin->save();
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, 'administrator', 'region', ?, ?)",
        [$admin->id, $granter, $approver],
    );
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    StaffSession::start(session()->driver());
    session()->put('csz.filler', str_repeat('x', 20000));

    $sizes = cszSizes($this->actingAs($admin->refresh())->get('/admin/sign-in-resets')->assertOk()->baseResponse);

    expect(array_keys($sizes))->toContain(config('session.cookie'))
        ->and(max($sizes))->toBeLessThanOrEqual(4096);
});

it('measures what a browser would keep', function () {
    $long = Cookie::create('a', str_repeat('b', 4095));
    $response = new Response;
    $response->headers->setCookie($long);

    expect(cszSizes($response))->toBe(['a' => 4096]);
});
