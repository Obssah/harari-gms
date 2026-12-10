<?php

namespace App\Console\Commands;

use App\Actions\Translation\ExportUiTranslations;
use Illuminate\Console\Command;

/**
 * Writes the approved strings into lang/{locale}.json (issue #92;
 * i18n.md §4.3). A person reviews and commits the files in a pull request.
 */
final class TranslationsExport extends Command
{
    protected $signature = 'gms:translations:export {locale?* : har, om or am; all three when left out}';

    protected $description = 'Write the approved UI translations into the language files.';

    public function handle(ExportUiTranslations $export): int
    {
        /** @var list<string> $locales */
        $locales = $this->argument('locale') ?: ExportUiTranslations::LOCALES;

        foreach ($locales as $locale) {
            if (! in_array($locale, ExportUiTranslations::LOCALES, true)) {
                $this->error("Export har, om or am, not {$locale}; English is the source.");

                return self::FAILURE;
            }
        }

        foreach ($locales as $locale) {
            $result = $export->handle($locale);
            $this->info("lang/{$locale}.json: {$result['approved']} approved string(s) written, {$result['unchanged']} key(s) left as they were.");

            foreach ($result['stale'] as $key) {
                $this->warn("{$locale}: {$key} was approved against older English; check it again.");
            }
        }

        return self::SUCCESS;
    }
}
