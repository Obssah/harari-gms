<?php

namespace App\Support\Messaging;

use App\Support\Letters\LetterComposer;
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
    /** The language file key of each template: the outside texts, the receipt copy (issue #362), the letters (issue #274), and the replies of the short code (issue #1022). */
    public const KEYS = NoticeRenderer::KEYS + ReceiptCopyRenderer::KEYS + OtpCodeRenderer::KEYS + StaffAlertRenderer::KEYS + LetterComposer::KEYS + SmsReplyRenderer::KEYS;

    public function __construct(private readonly Translator $translator) {}

    public function text(string $template, string $locale): string
    {
        return $this->entry($template, $locale)['text'];
    }

    /**
     * The text in force and the locale it is in, which down the fallback
     * chain may not be the one asked for.
     *
     * @return array{text: string, locale: string}
     */
    public function entry(string $template, string $locale): array
    {
        $key = self::KEYS[$template] ?? throw new RuntimeException("Unknown template {$template}.");
        $chain = Locales::fallbackChain($locale);
        $approved = $this->approved($template, $chain);

        foreach ($chain as $candidate) {
            if (isset($approved[$candidate])) {
                return ['text' => $approved[$candidate], 'locale' => $candidate];
            }
            $line = $this->translator->get($key, [], $candidate, false);
            if (is_string($line) && $line !== '' && $line !== $key) {
                return ['text' => $line, 'locale' => $candidate];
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
