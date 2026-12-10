<?php

use App\Support\Locale\GmsMessageSelector;
use Illuminate\Translation\MessageSelector;

/*
| Plural rules per locale (i18n.md §3.4; issue #96), at n = 0, 1, 2, 5, 11
| and 21. Index 0 is the first form ("one"), 1 the second ("other").
| Harari follows the Amharic rule until Q33 is answered (A26).
*/

it('picks the plural form of each GMS locale', function (string $locale, array $expected) {
    $selector = new GmsMessageSelector;
    $indexes = array_map(fn (int $n): int => $selector->getPluralIndex($locale, $n), [0, 1, 2, 5, 11, 21]);

    expect($indexes)->toBe($expected);
})->with([
    'en: one at 1' => ['en', [1, 0, 1, 1, 1, 1]],
    'om: one at 1' => ['om', [1, 0, 1, 1, 1, 1]],
    'am: one at 0 and 1' => ['am', [0, 0, 1, 1, 1, 1]],
    'har: as Amharic (A26)' => ['har', [0, 0, 1, 1, 1, 1]],
]);

it('fixes what Laravel alone does for Harari', function () {
    expect((new MessageSelector)->getPluralIndex('har', 5))->toBe(0)
        ->and((new GmsMessageSelector)->getPluralIndex('har', 5))->toBe(1);
});

it('is the selector of the application translator', function () {
    expect(app('translator')->getSelector())->toBeInstanceOf(GmsMessageSelector::class);
});

it('chooses Harari and Amharic forms through trans_choice, also when Harari falls back', function () {
    $translator = app('translator');
    $translator->addLines(['test.days' => ':count ቀን|:count ቀናት'], 'am', '*');
    $translator->addLines(['test.days' => ':count har-one|:count har-other'], 'har', '*');
    $translator->addLines(['test.only_am' => ':count ቀን|:count ቀናት'], 'am', '*');
    $translator->addLines(['test.only_am' => ''], 'har', '*');

    expect(trans_choice('test.days', 1, [], 'har'))->toBe('1 har-one')
        ->and(trans_choice('test.days', 5, [], 'har'))->toBe('5 har-other')
        ->and(trans_choice('test.days', 0, [], 'am'))->toBe('0 ቀን')
        ->and(trans_choice('test.only_am', 0, [], 'har'))->toBe('0 ቀን')
        ->and(trans_choice('test.only_am', 11, [], 'har'))->toBe('11 ቀናት');
});
