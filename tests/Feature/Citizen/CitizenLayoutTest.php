<?php

use App\Support\Locale\Locales;
use Illuminate\Support\Facades\Route;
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
        ->assertSee('<link rel="stylesheet" href="'.asset('css/citizen.css').'">', escape: false)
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

    expect($html)->not->toContain('<style')
        ->and($html)->not->toContain('<script')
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

it('shows the three tasks, each a link once its screens exist and marked as coming until then', function () {
    $html = (string) $this->get('/en')->assertOk()->getContent();

    foreach (['file', 'track', 'rights'] as $task) {
        expect($html)->toContain('data-task="'.$task.'"')
            ->and($html)->toContain(e(__('home.'.$task, [], 'en')))
            ->and($html)->toContain(e(__('home.'.$task.'_text', [], 'en')));
    }
    expect(substr_count($html, e(__('home.soon', [], 'en'))))->toBe(1)
        ->and($html)->toContain('<a href="'.url('/en/file').'">'.e(__('home.file', [], 'en')).'</a>')
        ->and($html)->toContain('<a href="'.url('/en/track').'">'.e(__('home.track', [], 'en')).'</a>');

    Route::get('{locale}/rights', fn () => 'synthetic rights page')->name('citizen.rights');
    Route::getRoutes()->refreshNameLookups();

    $html = (string) $this->get('/en')->assertOk()->getContent();
    expect($html)->toContain('<a href="'.url('/en/rights').'">'.e(__('home.rights', [], 'en')).'</a>')
        ->and($html)->not->toContain(e(__('home.soon', [], 'en')));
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
