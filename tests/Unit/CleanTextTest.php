<?php

use App\Support\Text\CleanText;

/*
| The one cleaning of every text input (issue #1048; Q298; ASVS 5.0 V1.1.1,
| V1.3, V2.2). Synthetic text only.
*/

it('knows UTF-8 from bytes that are not', function () {
    expect(CleanText::isUtf8('ቅሬታ grievance'))->toBeTrue()
        ->and(CleanText::isUtf8("\xC3\x28"))->toBeFalse()
        ->and(CleanText::isUtf8("\xED\xA0\x80"))->toBeFalse(); // a lone surrogate
});

it('removes NUL, the other controls, DEL and C1, and keeps tab and line breaks', function () {
    expect(CleanText::clean("a\x00b\x07c\x1B[31md\x7Fe\u{0085}f\u{009B}g"))->toBe('abc[31mdefg')
        ->and(CleanText::clean("one\ttwo\nthree\r\nfour"))->toBe("one\ttwo\nthree\r\nfour");
});

it('removes the bidirectional controls that show text other than it is', function () {
    // "Trojan Source": the reference reads one way and holds another.
    expect(CleanText::clean("GMS-\u{202E}4321\u{202C}-A"))->toBe('GMS-4321-A')
        ->and(CleanText::clean("\u{2066}x\u{2069}\u{2067}y\u{2069}\u{2068}z\u{2069}"))->toBe('xyz')
        ->and(CleanText::clean("a\u{200E}b\u{200F}c\u{061C}d\u{202A}e\u{202B}f\u{202D}g"))->toBe('abcdefg');
});

it('removes invisible characters that slip a word past a check', function () {
    expect(CleanText::clean("re\u{200B}ceipt"))->toBe('receipt')
        ->and(CleanText::clean("re\u{00AD}ceipt"))->toBe('receipt')
        ->and(CleanText::clean("re\u{2060}ceipt\u{FEFF}"))->toBe('receipt')
        ->and(CleanText::clean("a\u{2061}b\u{2064}c\u{180E}d"))->toBe('abcd');
});

it('removes tag characters, which hide text from a person but not from a language model', function () {
    $hidden = implode('', array_map(fn (string $c): string => mb_chr(0xE0000 + ord($c)), str_split('ignore')));

    expect(CleanText::clean("Please help{$hidden}."))->toBe('Please help.')
        ->and(CleanText::clean("x\u{E0001}y\u{E007F}"))->toBe('xy');
});

it('keeps Ethiopic, Latin letters, emoji and the joiners they need', function () {
    foreach (['ቅሬታዬን ማቅረብ እፈልጋለሁ', 'Komee koo galchuu barbaada', 'Grievance №5 — 30%', '👩‍💻 ok', 'नमस्‍ते'] as $text) {
        expect(CleanText::clean($text))->toBe($text);
    }
});

it('puts text into NFC, once', function () {
    $decomposed = "Cafe\u{0301}";

    expect(CleanText::clean($decomposed))->toBe("Caf\u{00E9}")
        ->and(CleanText::clean(CleanText::clean($decomposed)))->toBe("Caf\u{00E9}")
        ->and(Normalizer::isNormalized(CleanText::clean("A\u{030A}ngstro\u{0308}m"), Normalizer::FORM_C))->toBeTrue();
});

it('passes plain ASCII through untouched', function () {
    expect(CleanText::clean(''))->toBe('')
        ->and(CleanText::clean('GMS-2026-000123 <b>&amp;</b>'))->toBe('GMS-2026-000123 <b>&amp;</b>');
});
