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

it('offers filing and tracking once each on the home page, filing as the one main action (ADR-0042; audit F1)', function () {
    $html = (string) $this->get('/en')->assertOk()->getContent();
    $main = substr($html, (int) strpos($html, '<main'), (int) strpos($html, '</main>') - (int) strpos($html, '<main'));

    expect($main)->toContain('<li data-task="file"><a class="button" href="'.url('/en/file').'">'.e(__('home.file', [], 'en')).'</a></li>')
        ->and($main)->toContain('<li data-task="track"><a class="button button-secondary" href="'.url('/en/track').'">'.e(__('home.track', [], 'en')).'</a></li>')
        ->and(substr_count($main, 'href="'.url('/en/file').'"'))->toBe(1)
        ->and(substr_count($main, 'href="'.url('/en/track').'"'))->toBe(1)
        ->and(substr_count($main, 'class="button"'))->toBe(1)
        ->and($main)->toContain('data-task="rights"')
        ->and($main)->toContain('<a href="'.url('/en/rights').'">'.e(__('home.rights', [], 'en')).'</a>')
        ->and($main)->toContain(e(__('home.rights_text', [], 'en')))
        ->and($html)->not->toContain(e(__('home.soon', [], 'en')));
});

it('keeps the home page flat: no picture, no card grid (ADR-0042; audit F2, F11)', function () {
    $html = (string) $this->get('/en')->assertOk()->getContent();

    expect($html)->not->toContain('hero-art')
        ->and($html)->not->toContain('class="task')
        ->and($html)->not->toContain('<img');
});

it('puts the languages in one menu that opens without script and names the language being read (ADR-0042; audit F8)', function () {
    $html = (string) $this->get('/am')->assertOk()->getContent();

    expect(substr_count($html, '<nav class="languages"'))->toBe(1)
        ->and($html)->toMatch('#<nav class="languages" aria-label="[^"]+">\s*<details>\s*<summary>#')
        ->and($html)->toContain('<span lang="am">'.e(Locales::nativeName('am')).'</span>');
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
