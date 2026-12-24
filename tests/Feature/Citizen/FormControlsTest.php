<?php

/*
| The citizen site's form controls (issue #1133): the radio button and the
| checkbox are drawn by the stylesheet, a short answer is a pill, a list
| has the site's own chevron and the file field is a drop zone. Each stays
| the browser's own control, so these tests hold the stylesheet to what
| keeps it usable: a visible mark and focus, the browser's control back
| with forced colours, a target of at least 44 px, and nothing fetched
| from another place.
*/

/** The citizen stylesheet. */
function fmcCss(): string
{
    static $css = null;

    return $css ??= (string) file_get_contents(public_path('css/citizen.css'));
}

it('draws the radio button and the checkbox itself, at 24 px, and fills the chosen one', function () {
    expect(fmcCss())->toMatch('/main input\[type="radio"\], main input\[type="checkbox"\] \{\s*-webkit-appearance: none; appearance: none;[^}]*width: 1\.5rem; height: 1\.5rem;[^}]*border: 2px solid var\(--ink-2\); border-radius: 50%;/')
        ->and(fmcCss())->toContain('main input[type="checkbox"] { border-radius: 7px; }')
        ->and(fmcCss())->toContain('main input[type="radio"]:checked, main input[type="checkbox"]:checked { background: var(--primary); border-color: var(--primary); }')
        ->and(fmcCss())->toContain('main input[type="radio"]:checked::before, main input[type="checkbox"]:checked::before { transform: scale(1); }');
});

it('gives the browser\'s own controls back with forced colours, where a drawn fill would not show', function () {
    expect(fmcCss())->toMatch('/@media \(forced-colors: active\) \{\s*main input\[type="radio"\], main input\[type="checkbox"\] \{ -webkit-appearance: auto; appearance: auto; \}/')
        ->and(fmcCss())->toMatch('/@media \(forced-colors: active\) \{[^@]*\.field select, \.search-row select \{ -webkit-appearance: auto; appearance: auto;/');
});

it('shows keyboard focus on the whole pill or card, once', function () {
    expect(fmcCss())->toContain('.option:has(input:focus-visible), .mode:has(input:focus-visible) { outline: 3px solid var(--focus); outline-offset: 2px; }')
        ->and(fmcCss())->toContain('.option:has(input:focus-visible) input, .mode:has(input:focus-visible) input { outline: none; }');
});

it('fills a chosen short answer, tints a chosen card, and keeps every choice at least 48 px tall', function () {
    expect(fmcCss())->toMatch('/\.option \{ gap: 10px; min-height: 48px;/')
        ->and(fmcCss())->toContain('.option:not(.option-wide):has(input[type="radio"]:checked) { color: var(--primary-ink); background: var(--primary);')
        ->and(fmcCss())->toContain('.option:has(input:checked) { border-color: var(--primary);');
});

it('makes a field and a list 52 px tall, with the site\'s own chevron on the list', function () {
    expect(fmcCss())->toMatch('/\.field input:not\(\[type="radio"\]\):not\(\[type="checkbox"\]\):not\(\[type="file"\]\), \.field select, \.search-row input, \.search-row select \{ min-height: 52px;/')
        ->and(fmcCss())->toMatch('/\.field select, \.search-row select \{\s*-webkit-appearance: none; appearance: none;[^}]*background-image: url\("data:image\/svg\+xml,/');
});

it('draws the file field as a drop zone with a button of at least 44 px', function () {
    expect(fmcCss())->toMatch('/\.files input\[type="file"\], \.field input\[type="file"\] \{[^}]*border: 2px dashed var\(--primary\);/')
        ->and(fmcCss())->toMatch('/input\[type="file"\]::file-selector-button \{\s*min-height: 44px;/');
});

it('marks a wrong field with a tint and its message with a sign, not by colour alone', function () {
    expect(fmcCss())->toContain('.field input[aria-invalid="true"], .field textarea[aria-invalid="true"], .field select[aria-invalid="true"] { border-width: 2px; background-color: var(--red-100); }')
        ->and(fmcCss())->toMatch('/\.error::before \{\s*content: "";/');
});

it('fetches nothing from another place: every picture in the stylesheet is in the stylesheet or on this site', function () {
    preg_match_all('/url\(\s*["\']?([^"\')]+)/', fmcCss(), $addresses);

    expect($addresses[1])->not->toBeEmpty();
    foreach ($addresses[1] as $address) {
        expect(str_starts_with($address, 'data:image/svg+xml,') || str_starts_with($address, '../fonts/'))->toBeTrue(substr($address, 0, 60));
    }
});

it('prints a chosen mark in black, and keeps the paper block last', function () {
    expect(fmcCss())->toContain('main input[type="radio"]:checked, main input[type="checkbox"]:checked { background: #000000; border-color: #000000; }');

    $last = (int) strrpos(fmcCss(), '@media print {');
    expect(substr_count(substr(fmcCss(), 0, $last), 'Paper (issue #918)'))->toBe(1);
});
