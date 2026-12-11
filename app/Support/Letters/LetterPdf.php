<?php

namespace App\Support\Letters;

use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QRMarkupSVG;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use RuntimeException;

/**
 * A letter's PDF, drawn from its frozen content on request (C15, E04,
 * FM-059; ADR-0026; Q104; issue #278). Nothing here changes what the letter
 * says: the paragraphs are printed as issued, each in its own language,
 * and the hash stays the hash of the content, not of the PDF. The QR code
 * opens the public check page for the letter's code.
 *
 * dompdf reads no remote file and runs no script; it reads fonts only from
 * resources/fonts (Noto Sans and Noto Sans Ethiopic, SIL OFL 1.1).
 */
final class LetterPdf
{
    /** The public page a letter's QR code opens. */
    public static function checkUrl(string $code): string
    {
        $host = (string) config('gms.citizen_host');
        if ($host === '') {
            throw new RuntimeException('GMS_CITIZEN_HOST is not set, so a letter cannot point to its check page.');
        }

        return 'https://'.$host.'/letters/'.$code;
    }

    /**
     * The letter as the HTML dompdf draws.
     *
     * @param  array<mixed>  $content  the issued content (LetterComposer::compose)
     */
    public function html(array $content, string $code, string $sha256): string
    {
        $locale = self::string($content, 'locale');
        $paragraphs = [];
        foreach (is_array($content['paragraphs'] ?? null) ? $content['paragraphs'] : [] as $paragraph) {
            if (! is_array($paragraph)) {
                throw new InvalidArgumentException('A letter paragraph is not an object.');
            }
            $lang = self::string($paragraph, 'lang');
            $paragraphs[] = [
                'text' => self::string($paragraph, 'text'),
                'lang' => $lang,
                // A paragraph not in the letter's language says which it is in (Q103).
                'note' => $lang === $locale ? null : __('letter.pdf.in_language', ['language' => (string) config("gms.locale_names.{$lang}", $lang)], $locale),
            ];
        }
        if ($paragraphs === []) {
            throw new InvalidArgumentException('The letter has no paragraphs.');
        }

        return view('letters.pdf', [
            'locale' => $locale,
            'fonts' => resource_path('fonts'),
            'reference' => self::string($content, 'reference'),
            'dateText' => self::string($content, 'date_text'),
            'paragraphs' => $paragraphs,
            'code' => $code,
            'sha256' => $sha256,
            'checkUrl' => self::checkUrl($code),
            'qr' => self::qr(self::checkUrl($code)),
        ])->render();
    }

    /**
     * The PDF's bytes.
     *
     * @param  array<mixed>  $content
     */
    public function render(array $content, string $code, string $sha256): string
    {
        $pdf = new Dompdf(self::options());
        $pdf->loadHtml($this->html($content, $code, $sha256), 'UTF-8');
        $pdf->render();

        return (string) $pdf->output();
    }

    /**
     * The renderer reads only the bundled fonts: no remote files, no PHP
     * and no JavaScript, whatever the letter text holds.
     */
    public static function options(): Options
    {
        $cache = storage_path('framework/cache/dompdf');
        File::ensureDirectoryExists($cache);

        $options = new Options;
        $options->setChroot([resource_path('fonts')]);
        $options->setFontDir($cache);
        $options->setFontCache($cache);
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setDefaultFont('Noto Sans');
        $options->setDefaultPaperSize('a4');

        return $options;
    }

    /** A QR code as an SVG data URI (no GD needed). */
    private static function qr(string $url): string
    {
        return (new QRCode(new QROptions([
            'outputInterface' => QRMarkupSVG::class,
            'outputBase64' => true,
            'eccLevel' => EccLevel::M,
            'addQuietzone' => true,
            'svgAddXmlHeader' => true,
            'connectPaths' => true,
            'drawLightModules' => false,
        ])))->render($url);
    }

    /** @param array<mixed> $values */
    private static function string(array $values, string $key): string
    {
        $value = $values[$key] ?? null;
        if (! is_string($value) || $value === '') {
            throw new InvalidArgumentException("The letter has no {$key}.");
        }

        return $value;
    }
}
