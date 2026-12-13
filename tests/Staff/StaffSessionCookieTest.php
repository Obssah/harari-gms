<?php

use App\Providers\StaffSiteServiceProvider;
use Symfony\Component\HttpFoundation\Cookie;

/*
| The staff session cookie is a __Host- cookie (threat model TM-4.4;
| ASVS V3.3.1; issue #685). A browser keeps a __Host- cookie only when it
| is Secure, has Path=/ and no Domain, so no other host under the same
| domain can set or overwrite the staff session. Read from what the
| sign-in page sends.
*/

it('sends the staff session as a Secure, HttpOnly __Host- cookie for / with no domain', function () {
    $response = $this->get('/login')->assertOk();

    $session = collect($response->headers->getCookies())->first(fn (Cookie $c): bool => $c->getName() === config('session.cookie'));

    expect(config('session.cookie'))->toBe('__Host-gms-staff-session')
        ->and($session)->toBeInstanceOf(Cookie::class)
        ->and($session->isSecure())->toBeTrue()
        ->and($session->isHttpOnly())->toBeTrue()
        ->and($session->getPath())->toBe('/')
        ->and($session->getDomain())->toBeNull()
        ->and($session->getSameSite())->toBe('lax');
});

it('makes the CSRF cookie follow the same rules', function () {
    $xsrf = collect($this->get('/login')->assertOk()->headers->getCookies())->first(fn (Cookie $c): bool => $c->getName() === 'XSRF-TOKEN');

    expect($xsrf)->toBeInstanceOf(Cookie::class)
        ->and($xsrf->isSecure())->toBeTrue()
        ->and($xsrf->getPath())->toBe('/')
        ->and($xsrf->getDomain())->toBeNull();
});

it('keeps the name ending in -session, as the deploy smoke script expects', function () {
    expect(StaffSiteServiceProvider::SESSION_COOKIE['session.cookie'])->toStartWith('__Host-')->toEndWith('-session');
});
