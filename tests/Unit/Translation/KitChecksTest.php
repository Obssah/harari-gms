<?php

use App\Support\Translation\KitChecks;

/*
| The kit import's checks (issue #94; i18n.md §3.3, §4.2). The strings are
| synthetic samples, not approved translations.
*/

it('reads placeholders as the database does: sorted, distinct, case kept', function () {
    expect(KitChecks::placeholders('Due :date at :time; :date again'))->toBe(['date', 'time'])
        ->and(KitChecks::placeholders(':Name and :name'))->toBe(['Name', 'name'])
        ->and(KitChecks::placeholders('At 10:30'))->toBe([])
        ->and(KitChecks::placeholders('No placeholders'))->toBe([]);
});

it('checks the script of the locale', function (string $locale, string $text, string $expected) {
    expect(KitChecks::script($locale, $text))->toBe($expected);
})->with([
    'amharic in ethiopic' => ['am', 'ደረሰኝ :receipt_tail', 'ok'],
    'harari in ethiopic' => ['har', 'ሰላም', 'ok'],
    'english pasted into amharic' => ['am', 'Your receipt', 'wrong'],
    'a latin acronym in amharic' => ['am', 'የ SMS መልእክት', 'mixed'],
    'oromo in latin' => ['om', 'Galmee kee :receipt_tail', 'ok'],
    'ethiopic pasted into oromo' => ['om', 'ደረሰኝ', 'wrong'],
    'placeholders only' => ['am', ':date, :time', 'ok'],
    'plural ranges are not letters' => ['am', '{1} :count ቀን|[2,*] :count ቀናት', 'ok'],
    'digits and punctuation' => ['har', '991', 'ok'],
]);

it('flags text over 1.5 times the English length', function () {
    expect(KitChecks::tooLong('Send', 'ላክ'))->toBeFalse()
        ->and(KitChecks::tooLong('Send', 'ላክላክ'))->toBeFalse()
        ->and(KitChecks::tooLong('Send', 'ላክላክላክላ'))->toBeTrue();
});
