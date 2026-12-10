<?php

namespace App\Actions\Translation;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Writes the approved strings of one locale into lang/{locale}.json
 * (issue #92; i18n.md §4.3). A person commits the result in a pull request,
 * so each release carries its strings and staging shows what production
 * will.
 *
 * The file keeps exactly the keys of lang/en.json, in the same order. An
 * approved string replaces the file's text; a key with no approved string
 * keeps what the file had, or stays empty, and so falls back at run time.
 * Stale strings (approved against older English) are written and listed,
 * for the reviewers to check again.
 */
final class ExportUiTranslations
{
    public const LOCALES = ['har', 'om', 'am'];

    /**
     * @return array{approved: int, unchanged: int, stale: list<string>}
     */
    public function handle(string $locale, ?string $langDirectory = null): array
    {
        if (! in_array($locale, self::LOCALES, true)) {
            throw new InvalidArgumentException("Export har, om or am, not {$locale}; English is the source.");
        }

        $directory = $langDirectory ?? lang_path();
        $english = $this->read("{$directory}/en.json");
        $current = is_file("{$directory}/{$locale}.json") ? $this->read("{$directory}/{$locale}.json") : [];

        /** @var list<object{key: string, text: string, stale: bool}> $rows */
        $rows = DB::select('SELECT key, text, stale FROM config.approved_ui_translations(?)', [$locale]);

        $approved = [];
        $stale = [];
        foreach ($rows as $row) {
            if (array_key_exists($row->key, $english)) {
                $approved[$row->key] = $row->text;
                if ($row->stale) {
                    $stale[] = $row->key;
                }
            }
        }

        $out = [];
        $unchanged = 0;
        foreach (array_keys($english) as $key) {
            $out[$key] = $approved[$key] ?? $current[$key] ?? '';
            if (! isset($approved[$key])) {
                $unchanged++;
            }
        }

        file_put_contents(
            "{$directory}/{$locale}.json",
            json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n",
        );

        return ['approved' => count($approved), 'unchanged' => $unchanged, 'stale' => $stale];
    }

    /** @return array<string, string> */
    private function read(string $path): array
    {
        /** @var array<string, string> $data */
        $data = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);

        return $data;
    }
}
