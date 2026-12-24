<?php

/*
| The stylesheet of the panel beside the account forms (issue #1137): a
| banner on a phone and a side panel from 60rem, hidden on paper, plain
| under forced colours, and with no file from elsewhere.
*/

function ausCss(): string
{
    return (string) file_get_contents(public_path('css/citizen.css'));
}

/** The panel's part of the stylesheet. */
function ausBlock(): string
{
    $css = ausCss();
    $start = strpos($css, ' * The account pages beside a gate of Harar (issue #1137; ADR-0045)');
    $end = strpos($css, ' * Paper (issue #918).');

    expect($start)->not->toBeFalse()
        ->and($end)->toBeGreaterThan((int) $start);

    return substr($css, (int) $start, (int) $end - (int) $start);
}

it('lays the panel along the card\'s top on a phone and stands it at its side from 60rem', function () {
    $block = ausBlock();

    expect($block)->toContain('.auth-side {')
        ->and($block)->toContain('.auth-side .auth-photo img { width: 100%; height: 100%; object-fit: cover;')
        ->and($block)->toMatch('/@media \(min-width: 60rem\) \{\s*\.has-band > \.wrap\.narrow\.auth-card\.has-side \{[^}]*padding-inline-start: calc\(25rem \+ var\(--card-pad\)\);/')
        ->and($block)->toMatch('/\.auth-side p\.auth-side-line, \.auth-side-points \{ display: none; \}/');
});

it('leaves the panel off paper, shows it plain under forced colours, and moves the picture only when motion is welcome', function () {
    $block = ausBlock();

    expect($block)->toMatch('/@media print \{\s*\.auth-side \{ display: none; \}/')
        ->and($block)->toMatch('/@media \(forced-colors: active\) \{[^@]*\.auth-side \.auth-photo, \.auth-side::after \{ display: none; \}/')
        ->and($block)->toMatch('/@media \(prefers-reduced-motion: no-preference\) and \(min-width: 60rem\) \{\s*\.auth-side \.auth-photo img \{ animation:/')
        ->and(substr_count($block, 'animation:'))->toBe(1)
        ->and($block)->not->toContain('url(')
        ->and($block)->not->toContain('!important');
});
