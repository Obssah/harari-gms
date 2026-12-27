<?php

use App\Domain\Intake\ContactAddress;

/*
| An Ethiopian mobile number, the only name a citizen signs in with
| (ADR-0050; issue #1254). The phone field's pattern stops a wrong number
| in the browser before the form is sent; isMobile() is what the server
| takes. The two must agree, or the browser would refuse a number the
| server takes, or let through one it refuses.
*/

/** Whether the pattern matches the whole text, as a browser applies it: anchored at both ends, with the `v` flag (PCRE has no `v`; `u` reads these escapes alike). */
function cmaBrowserTakes(string $typed): bool
{
    return preg_match('/^(?:'.ContactAddress::MOBILE_PATTERN.')$/u', $typed) === 1;
}

it('takes a mobile number in each way people write one, as +251 and nine digits', function (string $typed, string $stored) {
    expect(ContactAddress::isMobile($typed))->toBeTrue()
        ->and(ContactAddress::normalise('sms', $typed))->toBe($stored)
        ->and(cmaBrowserTakes($typed))->toBeTrue();
})->with([
    'after +251, as the box asks' => ['911234567', '+251911234567'],
    'with the leading 0' => ['0911234567', '+251911234567'],
    'in groups' => ['0911 234 567', '+251911234567'],
    'after +251, in groups' => ['911 234 567', '+251911234567'],
    'in full' => ['+251911234567', '+251911234567'],
    'in full, in groups' => ['+251 911 234 567', '+251911234567'],
    'without the +' => ['251911234567', '+251911234567'],
    'with dashes' => ['091-123-4567', '+251911234567'],
    'with the code in brackets' => ['(+251) 911-234-567', '+251911234567'],
    'a 07 number' => ['0711 234 567', '+251711234567'],
    'a 7 number after +251' => ['711234567', '+251711234567'],
]);

it('refuses an email address and every number that is not an Ethiopian mobile', function (string $typed) {
    expect(ContactAddress::isMobile($typed))->toBeFalse()
        ->and(cmaBrowserTakes($typed))->toBeFalse();
})->with([
    'an email address' => ['filer.one@example.invalid'],
    'empty' => [''],
    'words' => ['not a number'],
    'a fixed line' => ['0251 11 234 567'],
    'an 08 number' => ['0811234567'],
    'one digit short' => ['091123456'],
    'one digit long' => ['09112345678'],
    'after +251, one digit short' => ['91123456'],
    'a foreign number' => ['+12025550123'],
    'a + with no 251' => ['+911234567'],
    'a + before the 0' => ['+0911234567'],
    '251 and then the 0' => ['2510911234567'],
    'a letter in it' => ['0911 23a 567'],
]);

it('escapes every bracket, dash and plus in the pattern, as the browser\'s `v` flag requires', function () {
    $unescaped = preg_replace('/\\\\./', '', ContactAddress::MOBILE_PATTERN);

    expect(preg_match_all('/\[[^\]]*\]/', (string) $unescaped, $classes))->toBeGreaterThan(0);
    foreach ($classes[0] as $class) {
        // A dash between two digits is a range, as in [0-9]; any other must be escaped.
        expect((string) preg_replace('/\w-\w/', '', $class))->not->toMatch('/[()\-+]/');
    }
});
