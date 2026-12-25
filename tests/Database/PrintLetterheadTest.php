<?php

/*
| The printed documents' shared letterhead (design refresh, part 3; issue
| #1148): the regional emblem set inline (ADR-0045), the region over the
| system's name, and nothing read from outside the PDF renderer's own
| files.
*/

it('draws the emblem, the region, the system name and the lines set aside', function (): void {
    $html = view('pdf.letterhead', [
        'region' => 'Synthetic region & <state>',
        'system' => 'Synthetic portal',
        'aside' => ['Reference: SYN-1', 'Date: 1 January'],
    ])->render();

    expect($html)
        ->toContain('<div class="lh-region">Synthetic region &amp; &lt;state&gt;</div>')
        ->toContain('<div class="lh-system">Synthetic portal</div>')
        ->toContain('<td class="lh-aside">')
        ->toContain('<div>Reference: SYN-1</div>')
        ->toContain('<div class="lh-rule"></div>')
        ->toContain('<div class="lh-rule-gold"></div>')
        ->not->toContain('<state>');

    preg_match('/<td class="lh-mark"><img src="data:image\/svg\+xml;base64,([^"]+)"/', $html, $mark);
    $svg = (string) base64_decode($mark[1], true);
    expect($svg)->toBe((string) file_get_contents(public_path('img/emblem.svg')))
        ->and($svg)->toStartWith('<svg')
        ->and($svg)->not->toMatch('/https?:\/\/(?!www\.w3\.org\/2000\/svg)/');
});

it('sets an emblem inline that is paths only: no script, no picture, no link and no text', function (): void {
    $svg = (string) file_get_contents(public_path('img/emblem.svg'));

    expect(preg_match_all('/<([a-zA-Z][a-zA-Z0-9:]*)/', $svg, $tags))->toBeGreaterThan(1)
        ->and(array_values(array_unique($tags[1])))->toBe(['svg', 'path'])
        ->and($svg)->not->toMatch('/\bhref\b|\bon[a-z]+\s*=|<!ENTITY|<!DOCTYPE|url\(/i');
});

it('gives the emblem its room in the print styles', function (): void {
    $styles = (string) file_get_contents(resource_path('views/pdf/styles.blade.php'));

    expect($styles)->toContain('.lh-mark { width: 17mm; }')
        ->toContain('.lh-mark img { width: 14mm; height: 14mm; }');
});

it('leaves the aside out when there is none', function (): void {
    expect(view('pdf.letterhead', ['region' => 'R', 'system' => 'S'])->render())->not->toContain('lh-aside');
});

it('heads every printed document with the shared letterhead and styles', function (): void {
    foreach (['letters/pdf', 'intake/receipt-sheet', 'intake/paper-form', 'reports/pdf'] as $view) {
        $source = (string) file_get_contents(resource_path("views/{$view}.blade.php"));

        expect($source)->toContain("@include('pdf.styles')")
            ->toContain("@include('pdf.letterhead'")
            ->not->toContain('http://')->not->toContain('https://');
    }
});
