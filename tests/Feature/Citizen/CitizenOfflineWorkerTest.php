<?php

use App\Support\Assets;
use App\Support\Locale\Locales;

/*
| Screen A30, the citizen site's service worker and its registration
| (issue #904; Q267; ADR-0021). It shows the offline page for a page that
| cannot be opened, and keeps nothing about a visitor: these tests read
| the two scripts and the pages that load them.
*/

/** A file under public/, read whole. */
function oswPublic(string $path): string
{
    $file = public_path($path);
    expect(is_file($file))->toBeTrue($path);

    return (string) file_get_contents($file);
}

it('answers only GET requests to this site, navigations from the network first', function () {
    $worker = oswPublic('sw.js');

    expect($worker)->toContain("if (request.method !== 'GET') {\n        return;\n    }")
        ->and($worker)->toContain("if (url.origin !== self.location.origin) {\n        return;\n    }")
        ->and($worker)->toContain('event.respondWith(fetch(request).catch(() => offlinePage(url)));')
        ->and($worker)->not->toContain('cache.put')
        ->and($worker)->not->toContain('importScripts')
        ->and($worker)->not->toContain('http');
});

it('keeps only files that are there and the offline pages, fetched without cookies', function () {
    $worker = oswPublic('sw.js');

    preg_match('/const ASSETS = \[(.*?)\];/s', $worker, $list);
    preg_match_all("/'([^']+)'/", $list[1], $assets);

    expect($assets[1])->toContain('/css/citizen.css')
        ->and($assets[1])->toContain('/js/citizen.js');
    foreach ($assets[1] as $asset) {
        expect(is_file(public_path($asset)))->toBeTrue($asset);
    }
    expect($worker)->toContain("const PAGES = LOCALES.map((locale) => '/' + locale + '/offline');")
        ->and($worker)->toContain("new Request(url, { cache: 'reload', credentials: 'omit' })");
});

it('registers the worker only where the browser allows it, for the whole site', function () {
    $script = oswPublic('js/citizen.js');

    expect($script)->toContain("'serviceWorker' in navigator")
        ->and($script)->toContain('window.isSecureContext')
        ->and($script)->toContain("{ scope: '/' }")
        // Uncompressed; ADR-0021's 50 KB budget is checked compressed in CitizenBudgetTest (#910). Raised from 16 KB for the upload in parts (#926), and from 24 KB for the install offer (#1110).
        ->and(strlen($script) + strlen(oswPublic('sw.js')))->toBeLessThan(28 * 1024);
});

it('names every language and the default for the worker on the home page', function () {
    $html = (string) $this->get('/am')->assertOk()->getContent();

    $query = http_build_query(['locales' => implode(',', Locales::all()), 'default' => Locales::default()]);
    expect($html)->toContain('data-sw="'.e(asset('sw.js').'?'.$query).'"')
        ->and($html)->toMatch('#<script src="'.preg_quote(Assets::url('js/citizen.js'), '#').'" nonce="[^"]+" defer data-sw="#');
});
