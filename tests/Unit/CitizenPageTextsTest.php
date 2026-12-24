<?php

use App\Actions\Config\CitizenPages;
use App\Support\Text\BuiltInPages;
use App\Support\Text\PageBlocks;

/*
| The English texts of the citizen site's own pages (issue #1112), in
| resources/content/citizen-pages/en: one for every page, within the
| limits the database keeps, plain text with headings and lists, and no
| reviewer's marks left in.
*/

it('has an English text for every page, within the limits, with no markup or notes left in', function (string $page) {
    $text = BuiltInPages::text($page);

    expect($text)->not->toBeNull();
    /** @var array{title: string, body: string} $text */
    expect($text['title'])->not->toBe('')
        ->and(mb_strlen($text['title']))->toBeLessThanOrEqual(CitizenPages::TITLE_MAX)
        ->and(mb_strlen($text['body']))->toBeGreaterThan(200)->toBeLessThanOrEqual(CitizenPages::BODY_MAX)
        ->and($text['body'])->not->toMatch('/<[a-z\/!]/i')
        ->and($text['body'])->not->toMatch('/⚠|TODO|TBD|\[\s*[A-Z]/')
        ->and(collect(PageBlocks::parse($text['body']))->pluck('kind')->unique()->sort()->values()->all())->toBe(['h2', 'p', 'ul']);
})->with(CitizenPages::PAGES);

it('has no text for a name that is not a page file', function (string $name) {
    expect(BuiltInPages::text($name))->toBeNull();
})->with(['faq', '../en/rights', 'Rights', 'rights.txt', '']);
