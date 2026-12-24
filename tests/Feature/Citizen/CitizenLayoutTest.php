<?php

use App\Support\Assets;
use App\Support\Locale\Locales;
use Illuminate\Testing\TestResponse;

/*
| The citizen pages' frame and screen A01 (Home), in Phase 2 (Q237;
| ADR-0021). The home page needs no database, so it is tested here; the
| emergency page that reads the numbers is in tests/Database.
*/

/** Every address a page points to: href, src and action values. @return list<string> */
function clyAddresses(TestResponse $response): array
{
    preg_match_all('/\s(?:href|src|action)="([^"]*)"/', (string) $response->getContent(), $matches);

    return $matches[1];
}

it('frames the home page in every language: wordmark, danger strip, skip link and its own stylesheet', function (string $locale) {
    $this->get("/{$locale}")
        ->assertOk()
        ->assertSee('<html lang="'.$locale.'">', escape: false)
        ->assertSee('<link rel="stylesheet" href="'.Assets::url('css/citizen.css').'">', escape: false)
        ->assertSee('<a class="skip" href="#main">', escape: false)
        ->assertSee('<main id="main" data-site="citizen"', escape: false)
        ->assertSee('href="'.url("/{$locale}/emergency").'"', escape: false)
        ->assertSee(__('brand.region', [], $locale))
        ->assertSee(__('site.danger', [], $locale))
        ->assertSee(__('home.title', [], $locale));
})->with(['en', 'am', 'om', 'har']);

it('points only at this site and phone numbers, never at another origin', function (string $locale) {
    $addresses = clyAddresses($this->get("/{$locale}")->assertOk());

    expect($addresses)->not->toBeEmpty();
    foreach ($addresses as $address) {
        expect(str_starts_with($address, url('/').'/') || str_starts_with($address, '#'))->toBeTrue($address);
    }
})->with(['en', 'har']);

it('needs no inline style or script, so the strict citizen CSP holds', function () {
    $html = (string) $this->get('/en')->assertOk()->getContent();

    // One script, from this site: it registers the offline page's service worker (A30; issue #904).
    preg_match_all('/<script\b[^>]*>/', $html, $scripts);
    expect($scripts[0])->toHaveCount(1)
        ->and($scripts[0][0])->toStartWith('<script src="'.Assets::url('js/citizen.js').'" nonce="')
        ->and($html)->not->toMatch('#<script\b[^>]*>[^<]+</script>#');

    expect($html)->not->toContain('<style')
        ->and($html)->not->toMatch('/\sstyle="/')
        ->and($html)->not->toMatch('/\son[a-z]+="/');
});

it('lists the shown languages by their native names, the current one marked, never a flag', function () {
    $html = (string) $this->get('/om')->assertOk()->getContent();

    foreach (Locales::shown() as $locale) {
        $current = $locale === 'om' ? ' aria-current="true"' : '';
        expect($html)->toContain('<a href="'.url("/{$locale}").'" lang="'.$locale.'" hreflang="'.$locale.'"'.$current.'>'.e(Locales::nativeName($locale)).'</a>');
    }
    expect($html)->not->toContain('lang="har" hreflang="har"')
        ->and($html)->not->toMatch('/flag|🇪🇹/u');
});

it('lists a hidden language only while the visitor is reading it', function () {
    expect(Locales::isHidden('har'))->toBeTrue();

    $this->get('/har')->assertOk()
        ->assertSee('<a href="'.url('/har').'" lang="har" hreflang="har" aria-current="true">'.e(Locales::nativeName('har')).'</a>', escape: false);
});

it('offers the three tasks: file and track from the hero, the rights pages from their banner', function () {
    $html = (string) $this->get('/en')->assertOk()->getContent();

    foreach (['file' => '/en/file', 'track' => '/en/track', 'rights' => '/en/rights'] as $task => $path) {
        expect($html)->toMatch('#<a class="button[a-z -]*" data-task="'.$task.'" href="'.preg_quote(url($path), '#').'">#')
            ->and($html)->toContain(e(__('home.'.$task, [], 'en')));
    }
    expect($html)->toContain(e(__('home.rights_text', [], 'en')))
        ->and($html)->toContain(e(__('home.rights_go', [], 'en')));
});

it('keeps the three tasks in the header of every page, in the bar and in the menu (issue #1129)', function () {
    $html = (string) $this->get('/am')->assertOk()->getContent();
    $bar = '';
    foreach (['file' => 'home.file', 'track' => 'home.track', 'rights' => 'site.nav_rights'] as $path => $key) {
        $bar .= '<li><a href="'.preg_quote(url('/am/'.$path), '#').'">'.preg_quote(e(__($key, [], 'am')), '#').'</a></li>\s*';
    }

    expect($html)->toMatch('#<nav class="header-links" aria-label="'.preg_quote(e(__('site.menu', [], 'am')), '#').'">\s*<ul class="header-nav">\s*'.$bar.'</ul>#');
    foreach (['file' => 'home.file', 'track' => 'home.track', 'rights' => 'rights.title'] as $path => $key) {
        expect($html)->toMatch('#<li><a href="'.preg_quote(url('/am/'.$path), '#').'"><svg class="icon"[^>]*>.*?</svg>\s*<span>'.preg_quote(e(__($key, [], 'am')), '#').'</span></a></li>#s');
    }
});

it('offers to sign in and to create an account on every page, in the bar and in the menu (ADR-0046; issue #1129)', function () {
    $html = (string) $this->get('/am')->assertOk()->getContent();
    $signIn = '<a href="'.url('/am/sign-in').'">'.e(__('site.sign_in', [], 'am')).'</a>';
    $create = '<a class="header-create" href="'.url('/am/account/create').'">'.e(__('site.create_account', [], 'am')).'</a>';

    expect($html)->toMatch('#<ul class="header-account" data-header="account">\s*<li>'.preg_quote($signIn, '#').'</li>\s*<li>'.preg_quote($create, '#').'</li>\s*</ul>#')
        ->and($html)->toMatch('#<p class="menu-account">\s*'.preg_quote($signIn, '#').'\s*'.preg_quote($create, '#').'\s*</p>#')
        ->and($html)->not->toContain('account-strip');
});

it('opens the menu from one button, with no script, and names it (issue #1129)', function () {
    $html = (string) $this->get('/am')->assertOk()->getContent();

    expect($html)->toMatch('#<details class="menu" data-header="menu">\s*<summary><span class="menu-button"><span class="menu-icon" aria-hidden="true"></span> <span class="menu-word">'.preg_quote(e(__('site.menu', [], 'am')), '#').'</span></span></summary>\s*<nav class="menu-panel" aria-label="'.preg_quote(e(__('site.menu', [], 'am')), '#').'">#')
        ->and(substr_count($html, '<details class="menu"'))->toBe(1)
        ->and($html)->not->toContain(' aria-current="page"');
});

it('keeps every link of the bar on one line, and gives the bar the width of the screen', function () {
    $css = (string) file_get_contents(public_path('css/citizen.css'));

    expect($css)->toContain('.site-header .wrap { max-width: 96rem; }')
        ->and($css)->toContain('.header-nav a { padding: 0 14px; white-space: nowrap;')
        ->and($css)->toMatch('/\.header-account a \{\s*display: inline-flex;[^}]*white-space: nowrap;/')
        ->and($css)->toMatch('/@media \(min-width: 76rem\) \{[^@]*\.menu \{ display: none; \}/')
        ->and($css)->not->toContain('account-strip');
});

it('opens the language list from the current language\'s name, with no script', function () {
    $html = (string) $this->get('/am')->assertOk()->getContent();

    expect($html)->toMatch('#<nav class="languages" aria-label="'.preg_quote(e(__('site.languages', [], 'am')), '#').'">\s*<details>\s*<summary>#')
        ->and($html)->toContain('<span class="languages-current">'.e(Locales::nativeName('am')).'</span>');
});

it('draws the home page\'s pictures in the page, hidden from screen readers, with sample values only; its images are the emblem and the photographs of Harar (ADR-0045; issue #1131)', function () {
    $html = (string) $this->get('/en')->assertOk()->getContent();

    expect($html)->toContain('<div class="hero-art" aria-hidden="true">')
        ->and($html)->not->toContain('hero-scene')
        ->and(substr_count($html, '<svg class="spot"'))->toBe(4)
        ->and($html)->toContain(e(__('track.reference', ['reference' => 'GMS-2019-000123'], 'en')))
        ->and(substr_count($html, '<img'))->toBe(7)
        ->and(substr_count($html, '<img class="mark" src="'.Assets::url('img/emblem.svg').'" width="40" height="40" alt="">'))->toBe(3)
        ->and(substr_count($html, '<img src="'.url('/img/harar').'/'))->toBe(4);
});

it('states the four promises of the Gate D home page', function () {
    $response = $this->get('/am')->assertOk();

    foreach (['anonymous', 'blocked', 'on_time', 'appeal'] as $promise) {
        $response->assertSee(__('home.promise.'.$promise, [], 'am'))
            ->assertSee(__('home.promise.'.$promise.'_text', [], 'am'));
    }
});

it('serves a stylesheet that loads nothing from elsewhere, with each font and its licence on this site', function () {
    $css = (string) file_get_contents(public_path('css/citizen.css'));

    expect($css)->not->toContain('@import')
        ->and($css)->not->toMatch('#url\(\s*["\']?(https?:)?//#i');

    preg_match_all('#url\(\.\./fonts/([a-z0-9-]+\.woff2)\)#', $css, $fonts);
    expect($fonts[1])->toHaveCount(4);
    foreach ($fonts[1] as $font) {
        expect(is_file(public_path('fonts/'.$font)))->toBeTrue($font);
    }
    expect(is_file(public_path('fonts/OFL-NotoSans.txt')))->toBeTrue()
        ->and(is_file(public_path('fonts/OFL-NotoSansEthiopic.txt')))->toBeTrue();
});
