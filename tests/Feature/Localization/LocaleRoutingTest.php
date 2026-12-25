<?php

/*
 * Ported from obssa/harari-ita-portal@9b1af658d063ceaf1f88be4afb55c678c845eb97:tests/Feature/Localization/LocaleRoutingTest.php.
 * Changes: content-page, switcher and link cases dropped (no pages yet);
 * GMS config, cookie and default; hidden-language and noindex cases added
 * (port-list.md part 2).
 */

use App\Support\Locale\Locales;

it('sends "/" to the default language when nothing else is known', function () {
    // Test requests carry a default Accept-Language; send an empty one.
    $response = $this->withHeader('Accept-Language', '')->get('/');

    $response->assertRedirect('/am')->assertHeader('Vary', 'Accept-Language, Cookie');
    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('Cache-Control'))->toContain('private');
});

it('follows the configured default language', function () {
    config(['gms.default_locale' => 'om']);

    $this->withHeader('Accept-Language', '')->get('/')->assertRedirect('/om');
});

it('sends "/" to the browser language', function (string $header, string $target) {
    $this->withHeader('Accept-Language', $header)->get('/')->assertRedirect($target);
})->with([
    ['en-US,en;q=0.9', '/en'],
    ['om-ET,om;q=0.9,en;q=0.8', '/om'],
    ['fr-FR,fr;q=0.9,am;q=0.5', '/am'],
    ['fr', '/am'],
]);

it('never sends a browser to a hidden language, but honours a visitor who chose it', function () {
    $this->withHeader('Accept-Language', 'har,en;q=0.5')->get('/')->assertRedirect('/en');
    $this->withUnencryptedCookie(Locales::COOKIE, 'har')->withHeader('Accept-Language', 'en')->get('/')->assertRedirect('/har');
});

it('prefers the remembered choice over the browser language', function () {
    $this->withUnencryptedCookie(Locales::COOKIE, 'om')
        ->withHeader('Accept-Language', 'en-US')
        ->get('/')
        ->assertRedirect('/om');
});

it('ignores a tampered language cookie', function () {
    $this->withUnencryptedCookie(Locales::COOKIE, 'xx')
        ->withHeader('Accept-Language', 'en')
        ->get('/')
        ->assertRedirect('/en');
});

it('keeps the query string, in its order, when redirecting', function () {
    $this->withHeader('Accept-Language', '')
        ->get('/?utm_source=telegram&utm_campaign=launch')
        ->assertRedirect('/am?utm_source=telegram&utm_campaign=launch');
});

it('starts no session on "/"', function () {
    $this->withHeader('Accept-Language', '')->get('/')->assertCookieMissing(config('session.cookie'));
});

it('serves the home page in every language with the right lang attribute', function (string $locale) {
    $this->get("/{$locale}")
        ->assertOk()
        ->assertSee('<html lang="'.$locale.'">', escape: false)
        ->assertSee(__('brand.system', [], $locale));
})->with(['en', 'am', 'om', 'har']);

it('shows Amharic on the Harari page for a text Harari does not have, never raw keys', function () {
    // lang/har.json has texts since issue #1153: empty one for this test, so the fallback shows.
    $translator = app('translator');
    $translator->load('*', '*', 'har');
    $loaded = (fn () => $this->loaded)->call($translator);
    $loaded['*']['*']['har']['brand.system'] = '';
    $translator->setLoaded($loaded);

    $this->get('/har')
        ->assertOk()
        ->assertSee(__('brand.system', [], 'am'))
        ->assertDontSee('brand.system');
});

it('returns 404 for languages the GMS does not serve', function (string $path) {
    $this->get($path)->assertNotFound();
})->with(['/fr', '/EN', '/amh', '/hr', '/about']);

it('lists the shown language versions and the default for search engines, never a hidden one', function () {
    $response = $this->get('/om')->assertOk();

    foreach (['om', 'am', 'en'] as $locale) {
        $response->assertSee('<link rel="alternate" hreflang="'.$locale.'" href="'.url("/{$locale}").'">', escape: false);
    }
    $response->assertDontSee('hreflang="har"', escape: false)
        ->assertSee('<link rel="alternate" hreflang="x-default" href="'.url('/am').'">', escape: false)
        ->assertSee('<link rel="canonical" href="'.url('/om').'">', escape: false);

    config(['gms.hidden_locales' => []]);
    $this->get('/om')->assertSee('<link rel="alternate" hreflang="har" href="'.url('/har').'">', escape: false);
});

it('keeps every page out of search engines outside production, and a hidden language everywhere', function () {
    $this->get('/om')->assertHeader('X-Robots-Tag', 'noindex, nofollow');

    $this->app['env'] = 'production';
    expect($this->get('/om')->headers->has('X-Robots-Tag'))->toBeFalse();
    $this->get('/har')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
});

it('remembers the language a visitor chose, in a cookie that holds only the language', function () {
    $cookie = collect($this->get('/om')->headers->getCookies())->firstWhere(fn ($c) => $c->getName() === Locales::COOKIE);

    expect($cookie)->not->toBeNull()
        ->and($cookie->getValue())->toBe('om')
        ->and($cookie->isHttpOnly())->toBeTrue()
        ->and($cookie->getSameSite())->toBe('lax');
});

it('does not set the cookie again when it already matches', function () {
    $this->withUnencryptedCookie(Locales::COOKIE, 'om')->get('/om')->assertCookieMissing(Locales::COOKIE);
});
