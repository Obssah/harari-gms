<?php

use App\Actions\Intake\ReceiptSheet;
use App\Domain\Intake\ReceiptCode;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| The receipt as a sheet to save or print (screen A15; ADR-0017 control 6;
| threat model §6.1 control 6a; issue #723; Q201). It holds the receipt,
| the notice tag when given, and fixed texts: nothing about the case, no
| PIN, and it looks nothing up (TM-3.2). The route is read as the citizen
| database role. Synthetic receipts only.
*/

function rshPost(string $uri, array $body): TestResponse
{
    return test()->asRole('gms_citizen', null, fn (): TestResponse => test()->postJson($uri, $body));
}

it('holds the receipt in groups of four, the tag when given, and every text in the sheet’s language', function () {
    $receipt = ReceiptCode::generate();
    $sheet = app(ReceiptSheet::class);
    $en = $sheet->layout($receipt, '7K3M', 'en');
    $am = $sheet->layout($receipt, null, 'am');
    $har = $sheet->layout($receipt, null, 'har');

    expect($en['receipt'])->toBe($receipt->display())
        ->and($en['receipt'])->toMatch('/^([0-9A-HJKMNP-TV-Z]{4}-){4}[0-9A-HJKMNP-TV-Z*~$=U]$/')
        ->and($en['tag'])->toBe('7K3M')
        ->and($am['tag'])->toBeNull()
        ->and(array_keys($en['texts']))->toBe(ReceiptSheet::TEXTS)
        ->and($en['texts']['pin'])->toBe('Your PIN is not on this paper. Never write it here, and never tell it to anyone, staff included.')
        ->and($am['texts']['title'])->toBe('የቅሬታ ደረሰኝዎ')
        ->and($am['system'])->toBe(__('brand.system', [], 'am'))
        ->and($har['texts']['title'])->toBe(__('receipt_sheet.title', [], 'har'))
        ->and($har['texts']['title'])->not->toBe('');
    foreach ([$en, $am] as $layout) {
        foreach ($layout['texts'] as $name => $text) {
            expect($text)->not->toBe('')->not->toStartWith('receipt_sheet.', $name);
        }
    }
});

it('refuses a notice tag that is not one', function (string $tag) {
    expect(fn () => app(ReceiptSheet::class)->layout(ReceiptCode::generate(), $tag, 'en'))
        ->toThrow(InvalidArgumentException::class, 'A notice tag is 4 Crockford base32 characters.');
})->with(['too short' => ['7K3'], 'a letter not in the alphabet' => ['7K3U'], 'lower case' => ['7k3m'], 'a new line after it' => ["7K3M\n"]]);

it('prints the receipt and the tag, escaped, with no PIN field and nothing about a case', function () {
    $receipt = ReceiptCode::generate();
    $sheet = app(ReceiptSheet::class);
    $with = $sheet->html($sheet->layout($receipt, '7K3M', 'en'));
    $without = $sheet->html($sheet->layout($receipt, null, 'en'));

    expect($with)->toContain('<html lang="en"')
        ->and($with)->toContain('<div class="receipt">'.$receipt->display().'</div>')
        ->and($with)->toContain('<div class="tag">7K3M</div>')
        ->and($with)->toContain('<p class="note">Our text messages and emails name your grievance only by this tag. They never say what it is about.</p>')
        ->and($with)->toContain('<p>We never ask for your PIN by phone, text message or email.</p>')
        ->and($with)->not->toContain('<script')
        ->and($with)->not->toContain('<input')
        ->and($without)->not->toContain('class="tag"')
        ->and($without)->not->toContain('Our text messages and emails');
});

it('runs no query, so it cannot tell a receipt that exists from one that does not (TM-3.2)', function () {
    $filed = ReceiptCode::generate();
    $unknown = ReceiptCode::generate();
    $sheet = app(ReceiptSheet::class);

    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });
    $a = $sheet->html($sheet->layout($filed, '7K3M', 'en'));
    $b = $sheet->html($sheet->layout($unknown, '7K3M', 'en'));
    $pdf = $sheet->pdf($filed, '7K3M', 'am');

    expect($queries)->toBe(0)
        ->and(str_replace($filed->display(), 'RECEIPT', $a))->toBe(str_replace($unknown->display(), 'RECEIPT', $b))
        ->and($pdf)->toStartWith('%PDF-')
        ->and($pdf)->toContain('+NotoSansEthiopic-Regular')
        ->and($pdf)->toMatch('#/MediaBox \[0\.0+ 0\.0+ 419\.53\d* 595\.28\d*\]#');
});

it('serves the sheet on /api/v1 as a PDF in the asked language, never cached', function () {
    $receipt = ReceiptCode::generate();

    $response = rshPost('/api/v1/receipts/sheet?lang=am', ['receipt' => strtolower(str_replace('-', ' ', $receipt->display())), 'notice_tag' => '7K3M'])->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('Content-Disposition', 'attachment; filename="receipt.pdf"')
        ->assertHeader('Content-Language', 'am');

    expect($response->getContent())->toStartWith('%PDF-')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('Cache-Control'))->not->toContain('public');

    rshPost('/api/v1/receipts/sheet', ['receipt' => $receipt->normalised(), 'notice_tag' => null])->assertOk()->assertHeader('Content-Language', 'en');
});

it('refuses a mistyped receipt or a bad tag before drawing anything', function (Closure $body, string $field) {
    rshPost('/api/v1/receipts/sheet', $body())->assertStatus(422)->assertJsonValidationErrors([$field]);
})->with([
    'no receipt' => [fn () => [], 'receipt'],
    'a wrong check character' => [function () {
        $good = ReceiptCode::generate()->normalised();

        return ['receipt' => substr($good, 0, 16).($good[16] === '0' ? '1' : '0')];
    }, 'receipt'],
    'a tag in lower case' => [fn () => ['receipt' => ReceiptCode::generate()->normalised(), 'notice_tag' => '7k3m'], 'notice_tag'],
    'a tag of five' => [fn () => ['receipt' => ReceiptCode::generate()->normalised(), 'notice_tag' => '7K3MA'], 'notice_tag'],
]);
