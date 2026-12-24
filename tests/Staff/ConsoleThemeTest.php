<?php

use App\Filament\Support\ConsoleTheme;
use App\Support\Assets;
use App\Support\Photos;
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

it('stands a gate of Harar beside the sign-in card of both consoles, from this site (issue #1137)', function (string $path): void {
    $html = (string) $this->get($path)->assertOk()->getContent();
    $start = (int) strpos($html, '<div class="console-gate" data-console-gate>');
    $gate = substr($html, $start, (int) strpos($html, 'class="fi-simple-main-ctn"') - $start);

    expect($start)->toBeGreaterThan(0)
        ->and($gate)->toContain('<source type="image/webp" srcset="'.Photos::srcset('gate-tall', 'webp').'"')
        ->and($gate)->toContain('<img src="'.Photos::url('gate-tall', 720, 'jpg').'"')
        ->and($gate)->toContain('loading="lazy"')
        ->and($gate)->toContain('<p class="console-gate-region">'.e(__('brand.region')).'</p>')
        ->and($gate)->toContain('<p class="console-gate-office">'.e(__('brand.office')).'</p>')
        ->and($gate)->toContain('<p class="console-gate-credit">'.e(__('credits.by', ['author' => 'Sailko'])).', CC BY 3.0 (creativecommons.org/licenses/by/3.0)</p>')
        ->and($gate)->not->toContain('<a ')
        ->and($gate)->not->toMatch('/\sstyle="/');

    preg_match_all('/\ssrc(?:set)?="([^"]*)"/', $gate, $loaded);
    foreach ($loaded[1] as $addresses) {
        foreach (explode(', ', $addresses) as $address) {
            expect($address)->toStartWith(rtrim(asset(''), '/').'/');
        }
    }
})->with(['/login', '/admin/login']);

it('shows the gate from 64rem only, and not on paper', function (): void {
    expect(cthCss())->toContain(".console-gate { display: none; }\n@media (min-width: 64rem) {")
        ->toMatch('/@media print \{\s*\.console-gate \{ display: none; \}/');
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
