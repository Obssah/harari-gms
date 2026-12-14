<?php

/*
| Paper (issue #918). A device in dark mode printed the citizen site in its
| dark colours, and with no backgrounds on paper the text came out near-white.
| The last block of the stylesheet puts the light colours back for print.
| The PDF check is in the accessibility notes.
*/

/** public/css/citizen.css, read whole. */
function prnCss(): string
{
    return (string) file_get_contents(public_path('css/citizen.css'));
}

/**
 * The custom properties set in a block of declarations.
 *
 * @return array<string, string>
 */
function prnTokens(string $block): array
{
    preg_match_all('/(--[a-z0-9-]+):\s*([^;]+);/', $block, $found, PREG_SET_ORDER);
    $tokens = [];
    foreach ($found as [, $name, $value]) {
        $tokens[$name] = trim($value);
    }

    return $tokens;
}

/** The body of the first block that opens with $opening, up to its matching brace. */
function prnBlock(string $css, string $opening, bool $last = false): string
{
    $start = $last ? strrpos($css, $opening) : strpos($css, $opening);
    expect($start)->not->toBeFalse();
    $depth = 0;
    $open = strpos($css, '{', (int) $start);
    for ($i = (int) $open; $i < strlen($css); $i++) {
        $depth += match ($css[$i]) {
            '{' => 1, '}' => -1, default => 0
        };
        if ($depth === 0) {
            return substr($css, (int) $open + 1, $i - (int) $open - 1);
        }
    }

    return '';
}

it('prints after every colour block, so print wins', function () {
    $css = prnCss();
    $print = strrpos($css, '@media print {');

    foreach (['@media (prefers-color-scheme: dark)', '@media (prefers-contrast: more)', '@media (prefers-contrast: more) and (prefers-color-scheme: dark)'] as $block) {
        expect($print)->toBeGreaterThan(strrpos($css, $block));
    }
});

it('puts back the light value of every colour the dark and contrast blocks change', function () {
    $css = prnCss();
    $light = prnTokens(prnBlock($css, ':root {'));
    $print = prnTokens(prnBlock($css, '@media print {', true));
    $changed = prnTokens(prnBlock($css, '@media (prefers-color-scheme: dark)'))
        + prnTokens(prnBlock($css, '@media (prefers-contrast: more)'));

    expect($changed)->not->toBeEmpty();
    foreach (array_keys($changed) as $token) {
        expect($print)->toHaveKey($token);
        $value = $light[$token] ?? null;
        if ($value !== null && preg_match('/^var\((--[a-z0-9-]+)\)$/', $value, $ref) === 1) {
            $value = $light[$ref[1]] ?? null;
        }
        if (! in_array($token, ['--ink', '--ink-2', '--line', '--line-strong', '--bg', '--surface', '--surface-2'], true)) {
            expect($print[$token])->toBe($value);
        }
    }
    // Text in black, on white, darker than the screen's light colours.
    expect($print['--ink'])->toBe('#000000')
        ->and($print['--bg'])->toBe('#FFFFFF')
        ->and($print['--surface'])->toBe('#FFFFFF');
});

it('leaves what the script adds for the screen off paper', function () {
    expect(prnBlock(prnCss(), '@media print {', true))
        ->toContain('.counter, .upload-progress, [data-outbox] { display: none; }')
        ->toContain('body { background: #FFFFFF; color: #000000; }');
});
