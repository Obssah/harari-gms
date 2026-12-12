<?php

namespace App\Support\Messaging;

use App\Domain\Messaging\TemplateProblem;
use App\Support\Letters\LetterComposer;
use InvalidArgumentException;

/**
 * The template linter of notifications.md §5.2 (issue #186; Q62), for one
 * outside text in one locale. Pure: the caller gives the deny-list and the
 * longest value of each variable. An empty text is not translated yet and
 * falls back, so it has nothing to check.
 *
 * 1. Only the template's allow-listed variables.
 * 2. Ethiopic (am, har): one UCS-2 segment, 67 code units with the longest
 *    values. Latin (om, en): GSM-7 only, at most 153 septets.
 * 3. No word of the deny-list, case aside: as a whole word in Latin script,
 *    anywhere in Ethiopic script, where words take prefixes and suffixes.
 * 4. The same placeholders as the English source.
 *
 * A letter template (issue #274) is content, not an outside text: it is
 * read after receipt + PIN, never sent by SMS, so only rules 1 and 4 apply.
 */
final class TemplateLinter
{
    public const ETHIOPIC_LIMIT = 67;

    public const LATIN_LIMIT = 153;

    public const ETHIOPIC_LOCALES = ['am', 'har'];

    /** The variables each template may use (§5.1; the host name from #148; the receipt copy from #362; the OTP from #372; the letters from #274). */
    public const VARIABLES = [
        'citizen.notice.generic' => ['tag', 'site'],
        'citizen.notice.discreet' => ['tag'],
        'citizen.receipt_copy' => ['receipt'],
        'citizen.otp' => ['code'],
        'staff.alert' => ['count'],
    ] + LetterComposer::VARIABLES;

    /** The GSM 03.38 basic character set, one septet each. */
    private const GSM_BASIC = "@£\$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !\"#¤%&'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà";

    /** The GSM 03.38 extension table, two septets each (escape and character). */
    private const GSM_EXTENSION = "\f^{}\\[~]|€";

    /** @var list<string> */
    private readonly array $deniedWords;

    /**
     * @param  list<string>  $deniedWords
     * @param  array<string, string>  $longestValues  the longest value of each variable, by name
     */
    public function __construct(array $deniedWords, private readonly array $longestValues)
    {
        $words = [];
        foreach ($deniedWords as $word) {
            $word = trim($word);
            if (mb_strlen($word) >= 2) {
                $words[mb_strtolower($word)] = $word;
            }
        }
        $this->deniedWords = array_values($words);
    }

    /**
     * @return list<array{problem: TemplateProblem, detail: string}>
     */
    public function lint(string $template, string $locale, string $text, string $english): array
    {
        $allowed = self::VARIABLES[$template] ?? throw new InvalidArgumentException("Unknown template {$template}.");
        if (trim($text) === '') {
            return [];
        }

        $problems = [];
        $used = self::placeholders($text);

        foreach (array_diff($used, $allowed) as $name) {
            $problems[] = ['problem' => TemplateProblem::UnknownVariable, 'detail' => ":{$name}"];
        }

        if ($used !== self::placeholders($english)) {
            $problems[] = ['problem' => TemplateProblem::PlaceholdersDiffer, 'detail' => implode(' ', array_map(fn (string $n): string => ":{$n}", $used))];
        }

        if (self::isLetter($template)) {
            return $problems;
        }

        $rendered = $this->render($text, $allowed);
        if (in_array($locale, self::ETHIOPIC_LOCALES, true)) {
            $units = intdiv(strlen((string) mb_convert_encoding($rendered, 'UTF-16LE', 'UTF-8')), 2);
            if ($units > self::ETHIOPIC_LIMIT) {
                $problems[] = ['problem' => TemplateProblem::TooLong, 'detail' => "{$units} > ".self::ETHIOPIC_LIMIT];
            }
        } else {
            [$septets, $foreign] = self::septets($rendered);
            if ($foreign !== []) {
                $problems[] = ['problem' => TemplateProblem::NotGsm, 'detail' => implode(' ', $foreign)];
            }
            if ($septets > self::LATIN_LIMIT) {
                $problems[] = ['problem' => TemplateProblem::TooLong, 'detail' => "{$septets} > ".self::LATIN_LIMIT];
            }
        }

        $bare = (string) preg_replace('/:[A-Za-z_]+/', ' ', $text);
        foreach ($this->deniedWords as $word) {
            if (self::contains($bare, $word)) {
                $problems[] = ['problem' => TemplateProblem::DeniedWord, 'detail' => $word];
            }
        }

        return $problems;
    }

    public static function isLetter(string $template): bool
    {
        return array_key_exists($template, LetterComposer::VARIABLES);
    }

    /** @return list<string> the placeholder names, sorted, each once */
    private static function placeholders(string $text): array
    {
        preg_match_all('/:([A-Za-z_]+)/', $text, $matches);
        $names = array_values(array_unique($matches[1]));
        sort($names);

        return $names;
    }

    /** @param list<string> $allowed */
    private function render(string $text, array $allowed): string
    {
        $values = [];
        foreach ($allowed as $name) {
            $values[":{$name}"] = $this->longestValues[$name] ?? throw new InvalidArgumentException("No longest value for :{$name}.");
        }

        return strtr($text, $values);
    }

    /** @return array{0: int, 1: list<string>} the septets, and the characters outside GSM-7 */
    private static function septets(string $text): array
    {
        $septets = 0;
        $foreign = [];
        foreach (mb_str_split($text) as $char) {
            if (str_contains(self::GSM_BASIC, $char)) {
                $septets++;
            } elseif (str_contains(self::GSM_EXTENSION, $char)) {
                $septets += 2;
            } else {
                $septets++;
                $foreign[$char] = sprintf('U+%04X', mb_ord($char));
            }
        }

        return [$septets, array_values($foreign)];
    }

    private static function contains(string $text, string $word): bool
    {
        if (preg_match('/\p{Ethiopic}/u', $word) === 1) {
            return mb_stripos($text, $word) !== false;
        }

        return preg_match('/(?<![\pL\pN])'.preg_quote($word, '/').'(?![\pL\pN])/iu', $text) === 1;
    }
}
