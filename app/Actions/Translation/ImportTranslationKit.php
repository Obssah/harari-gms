<?php

namespace App\Actions\Translation;

use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use App\Support\Translation\KitChecks;
use App\Support\Translation\PluralForms;
use App\Support\Translation\TranslationFile;
use App\Support\Translation\TranslationFileException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Reads a translator kit back in (issue #94; i18n.md §4.2). Every string is
 * saved through config.edit_ui_translation, so it lands as a draft for a
 * second person to approve, with its revision and audit event.
 *
 * Per key:
 * - left out of the file, or empty in every form: skipped (untranslated)
 * - not a live key or plural form: listed as unknown
 * - the same as the current text: unchanged
 * - some plural forms empty: rejected (plural_incomplete)
 * - placeholders other than the English: rejected (placeholders)
 * - no letter of the locale's script: rejected (script)
 * - refused by the database: rejected (refused)
 * - otherwise saved, with warnings for mixed script, for text over 1.5×
 *   the English length, and for a missed approved glossary term (#98)
 *
 * The whole import is refused unless the person is a translator or
 * language reviewer for the locale. Each import is recorded in
 * config.translation_imports.
 */
final class ImportTranslationKit
{
    public function __construct(
        private readonly KitUnits $units,
        private readonly TranslationFile $file,
        private readonly ManageGlossary $glossary,
    ) {}

    /**
     * @return array{id: string, saved: list<string>, unchanged: list<string>, unknown: list<string>, rejected: array<string, string>, warnings: array<string, list<string>>}
     *
     * @throws TranslationFileException when the file cannot be read
     * @throws AuthorizationException when the person holds no role for the locale
     */
    public function handle(StaffUser $staff, string $locale, string $path, string $fileName, ?string $sourceIp, ?string $langDirectory = null): array
    {
        $format = TranslationFile::formatOf($fileName) ?? throw new TranslationFileException('format');
        $values = $this->file->read($path, $format, $locale);

        return StaffContext::run($staff->id, function () use ($locale, $format, $values, $sourceIp, $langDirectory): array {
            $allowed = (bool) DB::scalar(
                "SELECT config.staff_acts_for_locale('translator', ?) OR config.staff_acts_for_locale('language_reviewer', ?)",
                [$locale, $locale],
            );
            if (! $allowed) {
                throw new AuthorizationException("Only a translator or language reviewer for {$locale} imports its strings.");
            }

            $report = ['saved' => [], 'unchanged' => [], 'unknown' => [], 'rejected' => [], 'warnings' => []];
            $glossary = $this->glossary->approved($locale);
            $known = [];

            foreach ($this->units->for($locale, $langDirectory) as $key => $unit) {
                $texts = [];
                foreach ($unit['forms'] as $form) {
                    $id = PluralForms::unitId($key, $form['name']);
                    $known[$id] = true;
                    if (array_key_exists($id, $values)) {
                        $texts[$form['name']] = trim(str_replace("\r\n", "\n", $values[$id]));
                    }
                }

                $filled = array_filter($texts, fn (string $text): bool => $text !== '');
                if ($filled === []) {
                    continue;
                }

                $text = PluralForms::join($unit['english'], $texts);
                $reason = match (true) {
                    count($filled) < count($unit['forms']) => 'plural_incomplete',
                    $text === $unit['text'] => null,
                    KitChecks::placeholders($text) !== KitChecks::placeholders($unit['english']) => 'placeholders',
                    KitChecks::script($locale, $text) === 'wrong' => 'script',
                    default => '',
                };

                if ($reason === null) {
                    $report['unchanged'][] = $key;

                    continue;
                }
                if ($reason !== '') {
                    $report['rejected'][$key] = $reason;

                    continue;
                }

                try {
                    DB::transaction(fn () => DB::select(
                        'SELECT config.edit_ui_translation(?, ?, ?, ?::inet)',
                        [$key, $locale, $text, $sourceIp],
                    ));
                } catch (QueryException) {
                    $report['rejected'][$key] = 'refused';

                    continue;
                }

                $report['saved'][] = $key;
                $warnings = [];
                if (KitChecks::script($locale, $text) === 'mixed') {
                    $warnings[] = 'mixed_script';
                }
                if (KitChecks::tooLong($unit['english'], $text)) {
                    $warnings[] = 'length';
                }
                if ($glossary->breaks($unit['english'], $text)) {
                    $warnings[] = 'glossary';
                }
                if ($warnings !== []) {
                    $report['warnings'][$key] = $warnings;
                }
            }

            $report['unknown'] = array_values(array_diff(array_keys($values), array_keys($known)));
            sort($report['unknown'], SORT_STRING);

            $id = (string) DB::scalar(
                'SELECT config.record_translation_import(?, ?, ?::jsonb, ?::inet)',
                [$locale, $format, json_encode([
                    'saved' => $report['saved'],
                    'unchanged' => $report['unchanged'],
                    'unknown' => $report['unknown'],
                    'rejected' => (object) $report['rejected'],
                    'warnings' => (object) $report['warnings'],
                ], JSON_THROW_ON_ERROR), $sourceIp],
            );

            return ['id' => $id] + $report;
        });
    }
}
