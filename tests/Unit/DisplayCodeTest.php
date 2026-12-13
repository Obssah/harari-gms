<?php

use App\Support\Crypto\DisplayCode;

/*
| The one-time enrolment code of a citizen display (C14; ADR-0030,
| proposed; issue #623).
*/

it('makes 12 characters of Crockford base 32 in three groups, all different', function () {
    $codes = [];
    for ($i = 0; $i < 200; $i++) {
        $code = DisplayCode::make();
        expect($code)->toMatch('/^[0-9A-HJKMNP-TV-Z]{4}-[0-9A-HJKMNP-TV-Z]{4}-[0-9A-HJKMNP-TV-Z]{4}$/');
        $codes[$code] = true;
    }

    // 2,400 draws miss one of the 32 characters with odds below 1 in 10^30.
    expect($codes)->toHaveCount(200)
        ->and(count(count_chars(str_replace('-', '', implode('', array_keys($codes))), 1)))->toBe(32);
});

it('reads a typed code forgivingly and hashes it as the database keeps it', function () {
    expect(DisplayCode::normalise('ab1c-d2ef-gh3k'))->toBe('AB1CD2EFGH3K')
        ->and(DisplayCode::normalise(' ab1c d2ef gh3k '))->toBe('AB1CD2EFGH3K')
        ->and(DisplayCode::normalise('OIL0-0000-0000'))->toBe('011000000000')
        ->and(DisplayCode::hash('ab1c-d2ef-gh3k'))->toBe(hash('sha256', 'AB1CD2EFGH3K', true))
        ->and(strlen(DisplayCode::hash('ab1c-d2ef-gh3k')))->toBe(32);

    foreach (['', 'AB1C-D2EF-GH3', 'AB1C-D2EF-GH3KX', 'AB1C-D2EF-GH3U', 'AB1C_D2EF_GH3K'] as $typed) {
        expect(DisplayCode::normalise($typed))->toBeNull();
    }

    expect(fn () => DisplayCode::hash('not a code'))->toThrow(InvalidArgumentException::class);
});
