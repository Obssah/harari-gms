<?php

use App\Support\Assets;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| Screen A30, the offline page the service worker keeps (issue #904;
| Q267). The numbers are the Q09 working numbers; the rows are changed as
| the test's own role and rolled back.
*/

function oflGet(string $uri): TestResponse
{
    return test()->asRole('gms_citizen', null, fn () => test()->get($uri));
}

it('says there is no connection and gives the numbers as one tap each, in the page language', function (string $locale) {
    $html = (string) oflGet("/{$locale}/offline")->assertOk()->getContent();

    expect($html)->toContain('<html lang="'.$locale.'">')
        ->and($html)->toContain(e(__('site.offline.title', [], $locale)))
        ->and($html)->toContain('<p class="offline-again"><a class="button" href="" data-offline="again">'.e(__('site.offline.again', [], $locale)).'</a>')
        ->and(strpos($html, 'href="tel:907"'))->toBeGreaterThan((int) strpos($html, 'href="tel:991"'))
        ->and($html)->toContain('<span class="line-name">'.e(__('api.hotline.police', [], $locale)).'</span>');
})->with(['en', 'am']);

it('holds nothing about a visitor and loads no script, so the worker can keep it', function () {
    $response = oflGet('/en/offline')->assertOk();
    $html = (string) $response->getContent();

    expect($html)->not->toContain('<script')
        ->and($html)->not->toContain('<form')
        ->and($html)->not->toContain('_token');
});

it('says so when no number can be shown', function () {
    DB::update('UPDATE config.hotlines SET shown = false');

    oflGet('/en/offline')->assertOk()
        ->assertSee(__('emergency.none', [], 'en'))
        ->assertDontSee('tel:', escape: false);
});

it('registers the worker from the emergency page as well as the home page', function () {
    expect((string) oflGet('/en/emergency')->assertOk()->getContent())
        ->toMatch('#<script src="'.preg_quote(Assets::url('js/citizen.js'), '#').'" nonce="[^"]+" defer data-sw="#');
});
