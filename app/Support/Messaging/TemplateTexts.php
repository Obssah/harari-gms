<?php

namespace App\Support\Messaging;

use App\Support\Locale\Locales;
use Illuminate\Support\Facades\DB;
use Illuminate\Translation\Translator;
use RuntimeException;

/**
 * The outside text in force for a template and locale (D08; issue #266;
 * notifications.md §5.1; Q99). Down the fallback chain (har → am → en;
 * om → en), each locale gives its approved template, else its language
 * file text; the first one found is used. Read as staff or the worker.
 */
final class TemplateTexts
{
    /** The language file key of each outside template. */
    public const KEYS = NoticeRenderer::KEYS + StaffAlertRenderer::KEYS;

    public function __construct(private readonly Translator $translator) {}

    public function text(string $template, string $locale): string
    {
        $key = self::KEYS[$template] ?? throw new RuntimeException("Unknown outside template {$template}.");
        $chain = Locales::fallbackChain($locale);
        $approved = $this->approved($template, $chain);

        foreach ($chain as $candidate) {
            if (isset($approved[$candidate])) {
                return $approved[$candidate];
            }
            $line = $this->translator->get($key, [], $candidate, false);
            if (is_string($line) && $line !== '' && $line !== $key) {
                return $line;
            }
        }

        throw new RuntimeException("No text for {$template} in {$locale}.");
    }

    /**
     * Puts the values in; only the template's own variables appear in a text.
     *
     * @param  array<string, string>  $values
     */
    public static function fill(string $text, array $values): string
    {
        $pairs = [];
        foreach ($values as $name => $value) {
            $pairs[':'.$name] = $value;
        }

        return strtr($text, $pairs);
    }

    /**
     * @param  list<string>  $locales
     * @return array<string, string> the approved text by locale
     */
    private function approved(string $template, array $locales): array
    {
        /** @var list<object{locale: string, text: string}> $rows */
        $rows = DB::select(
            "SELECT locale, text FROM config.message_templates WHERE template = ? AND status = 'approved' AND locale = ANY (?::text[])",
            [$template, '{'.implode(',', $locales).'}'],
        );

        $texts = [];
        foreach ($rows as $row) {
            $texts[$row->locale] = $row->text;
        }

        return $texts;
    }
}
