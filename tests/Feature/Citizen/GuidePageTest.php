<?php

use App\Support\Guide\CitizenGuide;

/*
| The citizen guide's page (issue #1249): /{locale}/guide in every
| language, each part with its steps, the button names in bold in the
| page's language, a picture beside the step it shows, the stages, and the
| ways to start; linked from the footer of every page, the home page, the
| rights page and the filing page. It needs no database.
*/

it('opens the guide in every language, with its contents and every part', function (string $locale) {
    $html = (string) $this->get("/{$locale}/guide")->assertOk()->getContent();

    expect($html)->toContain('<html lang="'.$locale.'">')
        ->and($html)->toContain(e(__('guide.title', [], $locale)))
        ->and($html)->toContain('data-guide="contents"');
    foreach (CitizenGuide::sections() as $section) {
        expect($html)->toContain('<section class="guide-section" id="guide-'.$section['key'].'"')
            ->and($html)->toContain('<a href="#guide-'.$section['key'].'">')
            ->and($html)->toContain(e(__('guide.'.$section['key'].'.title', [], $locale)));
    }
})->with(['en', 'am', 'om', 'har']);

it('names each button in bold, marked as a key, in the words the page shows in that language', function (string $locale) {
    $html = (string) $this->get("/{$locale}/guide")->assertOk()->getContent();

    foreach (['home.file', 'filing.review.send', 'track.open', 'track.rate.send', 'track.appeal.send', 'site.create_account'] as $key) {
        expect($html)->toContain('<strong class="guide-key">'.e(__($key, [], $locale)).'</strong>');
    }
    // Other bold words, such as a step's title, are bold but not keys.
    expect($html)->toContain('<strong>'.e(str_replace(':review', __('filing.review.title', [], $locale), explode('**', __('guide.file.8', [], $locale))[1])).'</strong>');
    expect($html)->not->toContain('**')
        ->and($html)->not->toMatch('/:(file|send|open|review|rate)\b/');
})->with(['en', 'am', 'har']);

it('shows a picture of the screen beside its step, in the page\'s language, with its size and alt text', function () {
    $html = (string) $this->get('/am/guide')->assertOk()->getContent();

    foreach (CitizenGuide::shots() as $shot) {
        $picture = CitizenGuide::shot($shot, 'am');
        expect($html)->toContain('<figure class="guide-shot" data-guide-shot="'.$shot.'">')
            ->and($html)->toContain('<img src="'.$picture['url'].'" width="'.$picture['width'].'" height="'.$picture['height'].'" alt="'.e(__('guide.shot.'.$shot, [], 'am')).'" loading="lazy" decoding="async">')
            ->and($picture['url'])->toContain('/img/guide/citizen/am/');
    }
    expect((string) $this->get('/om/guide')->getContent())->toContain('/img/guide/citizen/en/home.webp');
});

it('explains every public stage by the name the tracking page gives it', function () {
    $html = (string) $this->get('/en/guide')->assertOk()->getContent();

    foreach (CitizenGuide::STAGES as $stage) {
        expect($html)->toContain('<li data-stage="'.$stage.'"><span class="guide-stage-dot" aria-hidden="true"></span><div><b>'.e(__('track.stage.'.$stage, [], 'en')).'</b> <span>'.e(__('guide.stages.'.$stage, [], 'en')).'</span></div></li>');
    }
});

it('offers the way to start where a part ends, and only within the site', function () {
    $html = (string) $this->get('/en/guide')->assertOk()->getContent();

    expect($html)->toContain('<a class="button button-cta" href="'.url('/en/file').'">'.e(__('home.file', [], 'en')))
        ->and($html)->toContain('<a class="button button-cta" href="'.url('/en/track').'">')
        ->and($html)->toContain('<a class="button" href="'.url('/en/sign-in').'">');
    preg_match_all('/\s(?:href|src|action)="([^"]*)"/', $html, $addresses);
    foreach ($addresses[1] as $address) {
        expect(str_starts_with($address, url('/').'/') || str_starts_with($address, '#'))->toBeTrue($address);
    }
});

it('needs no inline style or script, so the strict policy holds', function () {
    $response = $this->get('/har/guide')->assertOk();
    $html = (string) $response->getContent();

    expect($html)->not->toContain(' style=')
        ->and(preg_match_all('/<script(?![^>]*\snonce=)/', $html))->toBe(0)
        ->and((string) $response->headers->get('Content-Security-Policy'))->not->toContain('unsafe-inline');
});

it('links the guide from the footer of every page and from the home page\'s "How it works"', function () {
    $guide = url('/am/guide');

    expect((string) $this->get('/am/guide')->getContent())->toContain('<li><a href="'.$guide.'" data-footer="guide">'.e(__('guide.title', [], 'am')).'</a></li>')
        ->and((string) $this->get('/am')->getContent())->toContain('<p class="how-more"><a class="button" data-task="guide" href="'.$guide.'">');
});
