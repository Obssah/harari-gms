<?php

use App\Support\Assets;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| Screen A02b, the emergency and hotline numbers page of the citizen site
| (Q160, Q237). The numbers are the Q09 working numbers and made-up ones;
| the rows are changed as the test's own role and rolled back.
*/

function empGet(string $uri): TestResponse
{
    return test()->asRole('gms_citizen', null, fn () => test()->get($uri));
}

it('gives each shown number as one tap, emergency first, labelled in the page language', function (string $locale) {
    $html = (string) empGet("/{$locale}/emergency")->assertOk()->getContent();

    $police = strpos($html, 'href="tel:991"');
    $ambulance = strpos($html, 'href="tel:907"');
    $fire = strpos($html, 'href="tel:939"');

    expect($police)->toBeInt()
        ->and($ambulance)->toBeGreaterThan($police)
        ->and($fire)->toBeGreaterThan($ambulance)
        ->and($html)->toContain('<span class="line-name">'.e(__('api.hotline.police', [], $locale)).'</span>')
        ->and($html)->toContain(e(__('emergency.title', [], $locale)))
        ->and($html)->toContain('<html lang="'.$locale.'">');
})->with(['en', 'am', 'har']);

it('says a number is not yet confirmed until an administrator confirms it', function () {
    expect(substr_count((string) empGet('/en/emergency')->assertOk()->getContent(), e(__('emergency.unconfirmed', [], 'en'))))->toBe(3);

    DB::update("UPDATE config.hotlines SET confirmed = true WHERE kind = 'police'");

    $html = (string) empGet('/en/emergency')->assertOk()->getContent();
    expect(substr_count($html, e(__('emergency.unconfirmed', [], 'en'))))->toBe(2)
        ->and($html)->toMatch('#href="tel:991" data-kind="police">\s*<span class="line-name">[^<]*</span>\s*<span class="line-number">991</span>\s*</a>#');
});

it('leaves out a hidden number and shows the GMS hotline after the emergency lines', function () {
    DB::update("UPDATE config.hotlines SET shown = false WHERE kind = 'ambulance'");
    DB::insert("INSERT INTO config.hotlines (kind, number, confirmed) VALUES ('gms', '6060', true)");

    $html = (string) empGet('/en/emergency')->assertOk()->getContent();

    expect($html)->not->toContain('tel:907')
        ->and(strpos($html, 'tel:6060'))->toBeGreaterThan((int) strpos($html, 'tel:939'))
        ->and($html)->toContain('<a class="line line-gms" href="tel:6060" data-kind="gms">');
});

it('says so when no number can be shown', function () {
    DB::update('UPDATE config.hotlines SET shown = false');

    empGet('/en/emergency')->assertOk()
        ->assertSee(__('emergency.none', [], 'en'))
        ->assertDontSee('tel:', escape: false);
});

it('keeps the language switcher on the same page in every shown language', function () {
    $html = (string) empGet('/om/emergency')->assertOk()->getContent();

    foreach (['om', 'am', 'en'] as $locale) {
        expect($html)->toContain('<a href="'.url("/{$locale}/emergency").'" lang="'.$locale.'"');
    }
});

it('frames the letter check page in the citizen layout too', function () {
    empGet('/am/letters/ABCDEF0123456789ABCD')->assertNotFound()
        ->assertSee('<link rel="stylesheet" href="'.Assets::url('css/citizen.css').'">', escape: false)
        ->assertSee('<a href="'.url('/en/letters/ABCDEF0123456789ABCD').'" lang="en"', escape: false)
        ->assertSee(__('api.letter.not_found', [], 'am'));
});

it('draws a picture in the header band of each information page, hidden from screen readers (ADR-0044)', function (string $path, string $picture) {
    $html = (string) empGet($path)->assertOk()->getContent();

    expect($html)->toContain('<span class="page-head-art"><svg class="spot" viewBox="0 0 120 96" width="120" height="96" aria-hidden="true" focusable="false">')
        ->and(substr_count($html, 'class="page-head-art"'))->toBe(1)
        ->and($html)->not->toMatch('/\sstyle="/');
    expect((string) file_get_contents(resource_path('views/components/citizen/spot.blade.php')))->toContain("@case('{$picture}')");
})->with([
    'emergency' => ['/en/emergency', 'call'],
    'where else' => ['/am/where-else', 'where'],
    'walk-in' => ['/en/walk-in', 'desk'],
    'rights' => ['/en/rights', 'rights'],
    'stories' => ['/en/stories', 'talk'],
    'open data' => ['/en/open-data', 'data'],
]);
