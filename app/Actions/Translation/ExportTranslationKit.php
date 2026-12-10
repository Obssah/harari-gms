<?php

namespace App\Actions\Translation;

use App\Support\Translation\TranslationFile;
use InvalidArgumentException;

/**
 * Writes the translator kit for one locale (issue #94; i18n.md §4.2): every
 * live key, one unit per plural form, in XLIFF 1.2, xlsx, csv or json.
 * Screen D14 offers the download; gms:translations:kit writes it from the
 * command line.
 */
final class ExportTranslationKit
{
    public function __construct(
        private readonly KitUnits $units,
        private readonly TranslationFile $file,
    ) {}

    /** @return string the path of the new file */
    public function handle(string $locale, string $format, string $directory, ?string $langDirectory = null): string
    {
        if (! in_array($locale, ExportUiTranslations::LOCALES, true)) {
            throw new InvalidArgumentException("A kit is for har, om or am, not {$locale}.");
        }
        if (! array_key_exists($format, TranslationFile::FORMATS)) {
            throw new InvalidArgumentException("No kit format {$format}.");
        }

        $rows = [];
        foreach ($this->units->for($locale, $langDirectory) as $unit) {
            array_push($rows, ...$unit['rows']);
        }

        if (! is_dir($directory)) {
            mkdir($directory, 0775, true);
        }
        $path = sprintf('%s/gms-%s-%s-%s.%s', $directory, $locale, now('UTC')->format('Ymd-His'), bin2hex(random_bytes(3)), TranslationFile::FORMATS[$format]);
        $this->file->write($path, $format, $locale, $rows);

        return $path;
    }
}
