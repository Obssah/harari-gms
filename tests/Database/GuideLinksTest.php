<?php

use Illuminate\Testing\TestResponse;

/*
| The ways into the citizen guide from pages that read the database
| (issue #1249): the filing page's band leads to the filing steps, and the
| rights page offers the guide beside the other ways to get a hand.
*/

function glkGet(string $uri): TestResponse
{
    return test()->asRole('gms_citizen', null, fn () => test()->get($uri));
}

it('leads from the filing page to the filing steps of the guide', function (string $locale) {
    $html = (string) glkGet("/{$locale}/file")->assertOk()->getContent();

    expect($html)->toContain('<a href="'.url("/{$locale}/guide").'#guide-file" data-file="guide">')
        ->and($html)->toContain('<span>'.e(__('guide.home_link', [], $locale)).'</span>');
})->with(['en', 'am']);

it('offers the guide on the rights page, beside the other ways to get a hand', function () {
    $html = (string) glkGet('/en/rights')->assertOk()->getContent();

    expect($html)->toContain('<p class="notice here-tile guide-tile" data-pages="guide">')
        ->and($html)->toContain(e(__('guide.hand', [], 'en')).' <a href="'.url('/en/guide').'">'.e(__('guide.hand_link', [], 'en')).'</a>');
});
