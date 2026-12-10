<?php

namespace App\Console\Commands;

use App\Actions\Translation\ExportTranslationKit;
use App\Actions\Translation\ExportUiTranslations;
use App\Support\Translation\TranslationFile;
use Illuminate\Console\Command;

/**
 * Writes a translator kit for one locale (issue #94; i18n.md §4.2), for
 * translators who work outside the staff site. The import goes through
 * screen D14, where the person is signed in.
 */
final class TranslationsKit extends Command
{
    protected $signature = 'gms:translations:kit
        {locale : har, om or am}
        {--format=xliff : xliff, xlsx, csv or json}
        {--out= : the directory to write to; storage/app/translations by default}';

    protected $description = 'Write the translator kit for one language.';

    public function handle(ExportTranslationKit $export): int
    {
        $locale = (string) $this->argument('locale');
        $format = (string) $this->option('format');

        if (! in_array($locale, ExportUiTranslations::LOCALES, true)) {
            $this->error("A kit is for har, om or am, not {$locale}.");

            return self::FAILURE;
        }
        if (! array_key_exists($format, TranslationFile::FORMATS)) {
            $this->error('The format is one of: '.implode(', ', array_keys(TranslationFile::FORMATS)).'.');

            return self::FAILURE;
        }

        $out = $this->option('out');
        $path = $export->handle($locale, $format, is_string($out) && $out !== '' ? $out : storage_path('app/translations'));
        $this->info("Wrote {$path}.");

        return self::SUCCESS;
    }
}
