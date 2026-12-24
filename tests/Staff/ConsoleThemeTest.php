<?php

use App\Filament\Support\ConsoleTheme;
use App\Support\Assets;
use Filament\Facades\Filament;
use Filament\Support\Colors\Color;

/*
| The consoles' Jugol look (console design refresh): one palette, local
| Noto fonts, the regional emblem (ADR-0045) and console.css, on both panels.
*/

function cthCss(): string
{
    return (string) file_get_contents(public_path('css/console.css'));
}

it('gives both panels the Jugol palette, with teal-700 as primary 600', function (): void {
    foreach (['staff', 'admin'] as $id) {
        $colors = Filament::getPanel($id)->getColors();

        expect($colors)->toHaveKeys(['primary', 'gray', 'danger', 'success', 'warning', 'info'])
            ->and($colors['primary'][600])->toBe('#0B5E63')
            ->and($colors['gray'][50])->toBe('#F6F3EA');
    }
});

it('keeps white text readable on every 600 shade but warning, which falls back to ink on gold', function (): void {
    foreach (ConsoleTheme::colors() as $name => $shades) {
        $ratio = Color::calculateContrastRatio($shades[600], '#FFFFFF');

        if ($name === 'warning') {
            expect(Color::calculateContrastRatio($shades[400], $shades[950]))->toBeGreaterThanOrEqual(4.5);

            continue;
        }
        expect($ratio)->toBeGreaterThanOrEqual(4.5, "{$name} 600 on white");
    }
});

it('puts the stylesheet, the mark and the staff-only note on the sign-in page', function (): void {
    $html = (string) $this->get('/login')->assertOk()->getContent();

    expect($html)
        ->toContain('<link rel="stylesheet" href="'.Assets::url('css/console.css').'">')
        ->toContain('class="console-brand" data-console="staff"')
        ->toContain('<img class="mark console-mark" src="'.Assets::url('img/emblem.svg').'" width="40" height="40" alt="">')
        ->toContain('For authorised staff only. Every sign-in is recorded in the audit log.');

    // Fonts and stylesheets are local: every <link href> is on this site.
    preg_match_all('/<link[^>]+href="([^"]+)"/', $html, $links);
    expect($links[1])->not->toBeEmpty();
    foreach ($links[1] as $href) {
        expect($href)->toStartWith(rtrim(asset(''), '/').'/');
    }
});

it('names the admin console under the mark on /admin', function (): void {
    $html = (string) $this->get('/admin/login')->assertOk()->getContent();

    expect($html)->toContain('class="console-brand" data-console="admin"');
});

it('loads nothing from outside the site in console.css', function (): void {
    preg_match_all('/url\(([^)]*)\)/', cthCss(), $urls);

    expect($urls[1])->not->toBeEmpty();
    foreach ($urls[1] as $url) {
        expect($url)->toStartWith('../fonts/');
        expect(public_path('fonts/'.substr($url, strlen('../fonts/'))))->toBeFile();
    }
    expect(cthCss())->not->toContain('@import')->not->toContain('!important');
});

it('never sets a colour on Filament buttons, whose shades Filament picks for contrast', function (): void {
    preg_match_all('/([^{}]*\.fi-btn[^{}]*)\{([^}]*)\}/', cthCss(), $rules, PREG_SET_ORDER);

    expect($rules)->not->toBeEmpty();
    foreach ($rules as [, $selector, $body]) {
        expect($body)->not->toMatch('/(^|;)\s*(background(-color)?|color)\s*:/');
    }
});
