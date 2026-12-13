<?php

use App\Support\Locale\Locales;
use Symfony\Component\HttpFoundation\Cookie;

/*
| No cookie the citizen site writes is over 4096 bytes, name and value
| together (ASVS V3.3; issue #809). A language page writes the language,
| and also a session and a CSRF cookie, which the design did not expect
| before a session is needed (ADR-0020; Q230). The session stays on the
| server; the cookie holds only its encrypted id.
*/

it('writes every cookie of a language page under 4096 bytes, in every language', function (string $locale) {
    $cookies = $this->get('/'.$locale)->assertOk()->headers->getCookies();
    $sizes = [];
    foreach ($cookies as $cookie) {
        $sizes[$cookie->getName()] = strlen($cookie->getName()) + strlen(rawurlencode((string) $cookie->getValue()));
    }

    expect(array_keys($sizes))->toEqualCanonicalizing([Locales::COOKIE, config('session.cookie'), 'XSRF-TOKEN'])
        ->and(max($sizes))->toBeLessThanOrEqual(4096);
})->with(['en', 'am', 'om', 'har']);

it('writes no cookie at all on "/" and on the API', function () {
    expect($this->withHeader('Accept-Language', '')->get('/')->headers->getCookies())->toBe([])
        ->and($this->getJson('/api/v1/i18n/en')->headers->getCookies())->toBe([]);
});
