<?php

/*
| Installing the citizen site as an app (issue #1110; ADR-0021): the
| manifest in each language, the icons it names, and the header's install
| button and panel, which stay hidden until citizen.js shows them.
*/

it('serves a manifest in the page language that a browser can install from, with no session', function () {
    $response = $this->get('/am/manifest.webmanifest')->assertOk();

    expect($response->headers->get('Content-Type'))->toContain('application/manifest+json');
    $cookies = array_map(fn ($cookie) => $cookie->getName(), $response->headers->getCookies());
    expect($cookies)->not->toContain(config('session.cookie'))
        ->and($cookies)->not->toContain('XSRF-TOKEN');

    /** @var array{id: string, name: string, short_name: string, lang: string, start_url: string, scope: string, display: string, theme_color: string, icons: list<array{src: string, sizes: string, type: string, purpose: string}>} $manifest */
    $manifest = json_decode((string) $response->getContent(), true);
    expect($manifest['id'])->toBe('/')
        ->and($manifest['start_url'])->toBe('/am')
        ->and($manifest['scope'])->toBe('/')
        ->and($manifest['display'])->toBe('standalone')
        ->and($manifest['lang'])->toBe('am')
        ->and($manifest['theme_color'])->toBe('#073F43')
        ->and($manifest['name'])->toBe(__('brand.region', [], 'am').' · '.__('brand.system', [], 'am'))
        ->and($manifest['short_name'])->toBe(__('site.app_short', [], 'am'))
        ->and(array_column($manifest['icons'], 'sizes'))->toBe(['192x192', '512x512', '512x512'])
        ->and(array_column($manifest['icons'], 'purpose'))->toBe(['any', 'any', 'maskable']);

    foreach ($manifest['icons'] as $icon) {
        $path = public_path(ltrim((string) parse_url($icon['src'], PHP_URL_PATH), '/'));
        $size = getimagesize($path);
        expect($size)->not->toBeFalse()
            ->and($size[0].'x'.$size[1])->toBe($icon['sizes'])
            ->and($size['mime'])->toBe('image/png');
    }
});

it('starts the installed app in each language on that language\'s home page, as one app', function (string $locale) {
    $manifest = json_decode((string) $this->get("/{$locale}/manifest.webmanifest")->assertOk()->getContent(), true);

    expect($manifest['start_url'])->toBe('/'.$locale)
        ->and($manifest['id'])->toBe('/')
        ->and($manifest['short_name'])->not->toBe('');
})->with(['har', 'om', 'am', 'en']);

it('links the manifest and icons, and holds a hidden install button and panel that the script shows', function () {
    $html = (string) $this->get('/en')->assertOk()->getContent();

    expect($html)->toContain('<link rel="manifest" href="'.url('/en/manifest.webmanifest').'">')
        ->and($html)->toContain('<meta name="theme-color" content="#073F43">')
        ->and($html)->toContain('<link rel="apple-touch-icon" href="'.asset('icons/apple-touch-icon.png').'">')
        ->and($html)->toContain('<button class="install-button" type="button" hidden aria-expanded="false" aria-controls="install-panel" data-install>')
        ->and($html)->toContain('<button class="install-strip" type="button" hidden aria-expanded="false" aria-controls="install-panel" data-install>')
        ->and($html)->toContain('<section class="install-panel" id="install-panel" hidden aria-labelledby="install-title" data-install-panel>')
        ->and($html)->toContain(e(__('site.install_privacy', [], 'en')))
        ->and($html)->not->toMatch('/\sstyle="/');
    expect(is_file(public_path('icons/apple-touch-icon.png')))->toBeTrue();
});
