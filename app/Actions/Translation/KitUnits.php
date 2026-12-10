<?php

namespace App\Actions\Translation;

use App\Support\Translation\PluralForms;
use Illuminate\Support\Facades\DB;

/**
 * The state of every live UI key for one locale, as the translator kit
 * shows it (issue #94; i18n.md §4.2): the English, the Amharic reference
 * (for Harari), the current text and its state.
 *
 * The current text is the string in config.ui_translations, of any state,
 * or else the text the release carries in lang/{locale}.json. The
 * reference is the approved Amharic string, or else lang/am.json. The
 * note names the English changing since, the plural range, and the
 * approved glossary terms the English uses (#98).
 */
final class KitUnits
{
    public function __construct(private readonly ManageGlossary $glossary) {}

    /** XLIFF 1.2 target states, used in every format. */
    public const NEW = 'new';

    public const RELEASED = 'translated';

    public const DRAFT = 'needs-review-translation';

    public const APPROVED = 'final';

    /**
     * @return array<string, array{english: string, text: string, forms: list<array{name: string, prefix: string, text: string}>, rows: list<array{id: string, en: string, reference: string, text: string, state: string, note: string}>}>
     */
    public function for(string $locale, ?string $langDirectory = null): array
    {
        $directory = $langDirectory ?? lang_path();

        /** @var list<object{key: string, text: string}> $sources */
        $sources = DB::select('SELECT key, text FROM config.ui_source_strings WHERE retired_at IS NULL ORDER BY key');

        /** @var array<string, object{text: string, status: string, source_text: string}> $saved */
        $saved = [];
        foreach (DB::select('SELECT key, text, status, source_text FROM config.ui_translations WHERE locale = ?', [$locale]) as $row) {
            $saved[$row->key] = $row;
        }

        $released = $this->file("{$directory}/{$locale}.json");

        $reference = [];
        if ($locale === 'har') {
            $reference = $this->file("{$directory}/am.json");
            foreach (DB::select("SELECT key, text FROM config.approved_ui_translations('am')") as $row) {
                $reference[$row->key] = $row->text;
            }
        }

        $glossary = $this->glossary->approved($locale);

        $units = [];
        foreach ($sources as $source) {
            $row = $saved[$source->key] ?? null;
            $text = $row->text ?? $released[$source->key] ?? '';
            $stale = $row !== null && $row->source_text !== $source->text;
            $state = match (true) {
                $row === null => $text === '' ? self::NEW : self::RELEASED,
                $stale || $row->status === 'draft' => self::DRAFT,
                default => self::APPROVED,
            };

            $forms = PluralForms::split($source->text);
            $texts = PluralForms::splitTranslation($source->text, $text);
            $references = PluralForms::splitTranslation($source->text, $reference[$source->key] ?? '');

            $rows = [];
            foreach ($forms as $i => $form) {
                $notes = [];
                if ($stale) {
                    $notes[] = 'The English changed after this was translated.';
                }
                if ($form['prefix'] !== '') {
                    $notes[] = sprintf('Form %d of %d, for %s.', $i + 1, count($forms), trim($form['prefix']));
                }
                foreach ($glossary->check($form['text'], '') as $use) {
                    $notes[] = sprintf('Glossary: %s → %s.', $use['en'], $use['term']);
                }
                $rows[] = [
                    'id' => PluralForms::unitId($source->key, $form['name']),
                    'en' => $form['text'],
                    'reference' => $references[$form['name']] ?? '',
                    'text' => $texts[$form['name']] ?? '',
                    'state' => $state,
                    'note' => implode(' ', $notes),
                ];
            }

            $units[$source->key] = ['english' => $source->text, 'text' => $text, 'forms' => $forms, 'rows' => $rows];
        }

        return $units;
    }

    /** @return array<string, string> */
    private function file(string $path): array
    {
        if (! is_file($path)) {
            return [];
        }

        $data = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);

        return is_array($data) ? array_filter($data, 'is_string') : [];
    }
}
