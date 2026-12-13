<?php

use App\Domain\Intake\ReceiptCode;
use App\Domain\Intake\ReceiptPin;

/*
| threat-model.md §6.1, DEV-1 control 1: a CSPRNG receipt of 16 Crockford
| characters and a mod-37 check character that catches every single wrong
| character and every swap of neighbours.
*/

it('makes 16 Crockford characters and a check character', function () {
    $code = ReceiptCode::generate();

    expect($code->normalised())->toMatch('/^[0-9A-HJKMNP-TV-Z]{16}[0-9A-HJKMNP-TV-Z*~$=U]$/')
        ->and($code->display())->toMatch('/^([0-9A-HJKMNP-TV-Z]{4}-){4}[0-9A-HJKMNP-TV-Z*~$=U]$/');
});

it('reads back what it shows, however it is typed', function () {
    $code = ReceiptCode::generate();
    $typed = strtolower(str_replace('-', ' ', $code->display()));
    $typed = strtr($typed, ['0' => 'o', '1' => 'l']);

    expect(ReceiptCode::fromInput($code->display())?->normalised())->toBe($code->normalised())
        ->and(ReceiptCode::fromInput($typed)?->normalised())->toBe($code->normalised());
});

it('catches every single wrong character and every swap of neighbours', function () {
    for ($n = 0; $n < 25; $n++) {
        $good = ReceiptCode::generate()->normalised();
        $body = substr($good, 0, 16);
        $check = $good[16];

        for ($i = 0; $i < 16; $i++) {
            foreach (str_split(ReceiptCode::ALPHABET) as $other) {
                if ($other !== $body[$i]) {
                    $bad = substr_replace($body, $other, $i, 1).$check;
                    expect(ReceiptCode::fromInput($bad))->toBeNull();
                }
            }
            if ($i < 15 && $body[$i] !== $body[$i + 1]) {
                $swapped = $body;
                [$swapped[$i], $swapped[$i + 1]] = [$body[$i + 1], $body[$i]];
                expect(ReceiptCode::fromInput($swapped.$check))->toBeNull();
            }
        }

        foreach (str_split(ReceiptCode::CHECK_ALPHABET) as $otherCheck) {
            if ($otherCheck !== $check) {
                expect(ReceiptCode::fromInput($body.$otherCheck))->toBeNull();
            }
        }
    }
});

it('refuses the wrong length and characters outside the alphabet', function (string $input) {
    expect(ReceiptCode::fromInput($input))->toBeNull();
})->with(['', 'ABCD', 'ABCD-EFGH-JKMN-PQRS', 'ABCD-EFGH-JKMN-PQRS-TV', 'ABCD-EFGH-JKMN-PQRU-0']);

it('has no duplicates and even character frequencies over 50,000 receipts', function () {
    $seen = [];
    $counts = array_fill_keys(str_split(ReceiptCode::ALPHABET), 0);
    for ($i = 0; $i < 50000; $i++) {
        $body = substr(ReceiptCode::generate()->normalised(), 0, 16);
        $seen[$body] = true;
        foreach (count_chars($body, 1) as $byte => $n) {
            $counts[chr($byte)] += $n;
        }
    }

    $expected = 50000 * 16 / 32;
    $chiSquare = array_sum(array_map(fn (int $n): float => ($n - $expected) ** 2 / $expected, $counts));

    // 31 degrees of freedom; 83.6 is the critical value at p = 0.000001.
    // At p = 0.001 (61.1) a fair generator failed about one CI run in a
    // thousand, and did (issue #637). A biased one is far above either:
    // one draw in 64 turned into the first character gives about 6,000,
    // and one character twice as likely as the others about 23,000.
    expect(count($seen))->toBe(50000)
        ->and($chiSquare)->toBeLessThan(83.6);
});

it('accepts a PIN or short passphrase within the working rules (Q43)', function (string $pin, bool $ok) {
    expect(ReceiptPin::isAcceptable($pin))->toBe($ok);
})->with([
    ['4921', false],
    ['492107', true],
    ['000000', false],
    ['123456', false],
    ['654321', false],
    ['bunna ena shai', true],
    ['ሐረሪ ቡና', true],
    [str_repeat('ab', 33), false],
]);

it('hashes the PIN with Argon2id', function () {
    $hash = ReceiptPin::hash('492107');

    expect($hash)->toStartWith('$argon2id$')
        ->and(ReceiptPin::verify('492107', $hash))->toBeTrue()
        ->and(ReceiptPin::verify('492108', $hash))->toBeFalse();
});
