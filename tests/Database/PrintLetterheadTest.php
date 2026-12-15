<?php

/*
| The printed documents' shared letterhead (design refresh, part 3): the
| site's own mark drawn inline, the region over the system's name, and
| nothing read from outside the PDF renderer's own files.
*/

it('draws the mark, the region, the system name and the lines set aside', function (): void {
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
    expect($svg)->toStartWith('<svg')->toContain('fill="#F2B93B"')->toContain('stroke="#073F43"')
        ->and($svg)->not->toMatch('/https?:\/\/(?!www\.w3\.org\/2000\/svg)/');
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
