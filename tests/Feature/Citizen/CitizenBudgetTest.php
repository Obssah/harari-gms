<?php

use App\Support\Assets;

/*
| The citizen site's speed budget (ADR-0021; issue #910): at most 50 KB of
| compressed JavaScript on the filing flow, and the page language's font
| asked for with the stylesheet. The largest-contentful-paint figures from
| Lighthouse are in the accessibility notes.
*/

/** The size of a public file once gzip-compressed, in bytes. */
function bdgGzipped(string $path): int
{
    $file = public_path($path);
    expect(is_file($file))->toBeTrue($path);

    return strlen((string) gzencode((string) file_get_contents($file), 9));
}

it('keeps the scripts a filing page can load under 50 KB compressed', function () {
    $scripts = ['js/citizen.js', 'js/proof-of-work.js'];

    expect(array_sum(array_map(bdgGzipped(...), $scripts)))->toBeLessThanOrEqual(50 * 1024);
});

it('loads only the site\'s own scripts on a citizen page', function () {
    $html = (string) $this->get('/en')->assertOk()->getContent();

    preg_match_all('/<script\b[^>]*\ssrc="([^"]+)"/', $html, $sources);
    foreach ($sources[1] as $source) {
        expect(in_array($source, [Assets::url('js/citizen.js'), Assets::url('js/proof-of-work.js')], true))->toBeTrue($source);
    }
});

it('asks for the page language\'s regular font with the stylesheet', function (string $locale, string $font) {
    $html = (string) $this->get("/{$locale}")->assertOk()->getContent();

    expect($html)->toContain('<link rel="preload" href="'.asset('fonts/'.$font).'" as="font" type="font/woff2" crossorigin>')
        ->and(substr_count($html, 'rel="preload"'))->toBe(1)
        ->and(strpos($html, 'rel="preload"'))->toBeGreaterThan((int) strpos($html, 'rel="stylesheet"'));
})->with([
    'Amharic' => ['am', 'noto-sans-ethiopic-ethiopic-400-normal.woff2'],
    'Harari' => ['har', 'noto-sans-ethiopic-ethiopic-400-normal.woff2'],
    'English' => ['en', 'noto-sans-latin-400-normal.woff2'],
    'Afaan Oromoo' => ['om', 'noto-sans-latin-400-normal.woff2'],
]);
