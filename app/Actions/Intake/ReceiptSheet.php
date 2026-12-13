<?php

namespace App\Actions\Intake;

use App\Domain\Intake\ReceiptCode;
use App\Support\Letters\LetterPdf;
use Dompdf\Dompdf;
use InvalidArgumentException;

/**
 * The receipt as a sheet to save or print (screen A15 "download PDF";
 * ADR-0017 control 6; threat model §6.1 control 6a; issue #723; Q201).
 *
 * It holds the receipt, the notice tag when the citizen gives it, and how
 * to keep and use them: nothing about the case. It is drawn from what the
 * citizen sends and never looks anything up, so it cannot tell a known
 * receipt from an unknown one (TM-3.2), and the same receipt gives the
 * same sheet whoever asks. There is no PIN on it.
 *
 * dompdf draws it on portrait A5 with the letters' options (ADR-0026): the
 * bundled Noto fonts only, no remote file, no PHP and no JavaScript.
 */
final class ReceiptSheet
{
    /** The fixed texts, by the name the view uses. */
    public const TEXTS = ['title', 'receipt', 'tag', 'tag_note', 'keep', 'pin', 'never', 'open', 'lost'];

    /**
     * @return array{locale: string, system: string, receipt: string, tag: ?string, texts: array<string, string>}
     */
    public function layout(ReceiptCode $receipt, ?string $tag, string $locale): array
    {
        if ($tag !== null && preg_match('/^[0-9A-HJKMNP-TV-Z]{4}$/D', $tag) !== 1) {
            throw new InvalidArgumentException('A notice tag is 4 Crockford base32 characters.');
        }

        $texts = [];
        foreach (self::TEXTS as $name) {
            $texts[$name] = self::text('receipt_sheet.'.$name, $locale);
        }

        return [
            'locale' => $locale,
            'system' => self::text('brand.system', $locale),
            'receipt' => $receipt->display(),
            'tag' => $tag,
            'texts' => $texts,
        ];
    }

    /**
     * @param  array{locale: string, system: string, receipt: string, tag: ?string, texts: array<string, string>}  $layout
     */
    public function html(array $layout): string
    {
        return view('intake.receipt-sheet', ['layout' => $layout, 'fonts' => resource_path('fonts')])->render();
    }

    /** The sheet as a PDF, in $locale. */
    public function pdf(ReceiptCode $receipt, ?string $tag, string $locale): string
    {
        $pdf = new Dompdf(LetterPdf::options());
        $pdf->loadHtml($this->html($this->layout($receipt, $tag, $locale)), 'UTF-8');
        $pdf->setPaper('a5', 'portrait');
        $pdf->render();

        return (string) $pdf->output();
    }

    private static function text(string $key, string $locale): string
    {
        $text = __($key, [], $locale);
        if (! is_string($text)) {
            throw new InvalidArgumentException("The sheet text {$key} is not a single text.");
        }

        return $text;
    }
}
