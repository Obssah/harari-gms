<?php

namespace App\Domain\Sms;

use Normalizer;

/**
 * The keywords of the short code (ADR-0036 point 3; Q280): the first word
 * of a message, without regard to case or spaces. The Latin keywords work
 * in every language; each language may add aliases, chosen by its
 * translators and approved in D08 as the template sms.keyword.<keyword>
 * (part d2; Q295).
 */
enum SmsKeyword: string
{
    case Gms = 'GMS';
    case Status = 'STATUS';
    case Call = 'CALL';
    case Help = 'HELP';
    case Stop = 'STOP';

    /** The prefix of the D08 templates that hold each language's aliases. */
    public const TEMPLATE_PREFIX = 'sms.keyword.';

    /** What may stand between two aliases in a template: spaces, commas and the Ge'ez comma and semicolon. */
    private const SEPARATORS = '/[\s,;፣፤]+/u';

    /** Spaces and punctuation a sender may put before or after a keyword, in any script (the Ge'ez full stop and comma included). */
    private const TRIM = '/^[\s\p{P}]+|[\s\p{P}]+$/u';

    /**
     * The keyword a message starts with, or null for any other text: a
     * Latin keyword, else one of the aliases given (normalised word =>
     * keyword).
     *
     * @param  array<string, self>  $aliases
     */
    public static function of(#[\SensitiveParameter] string $text, array $aliases = []): ?self
    {
        $first = self::normalise(self::firstWord($text));

        return self::tryFrom($first) ?? ($aliases[$first] ?? null);
    }

    /** The first word of a message, as sent. */
    public static function firstWord(#[\SensitiveParameter] string $text): string
    {
        $words = preg_split('/\s+/u', trim($text), 2, PREG_SPLIT_NO_EMPTY);

        return is_array($words) && $words !== [] ? $words[0] : '';
    }

    /** A word as it is compared: NFC, capitals, without punctuation around it. */
    public static function normalise(string $word): string
    {
        $nfc = Normalizer::normalize($word, Normalizer::FORM_C);

        return mb_strtoupper((string) preg_replace(self::TRIM, '', is_string($nfc) ? $nfc : $word));
    }

    /**
     * The aliases a template text gives, normalised, each once.
     *
     * @return list<string>
     */
    public static function aliasesIn(string $text): array
    {
        $aliases = [];
        foreach (preg_split(self::SEPARATORS, $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $alias = self::normalise($word);
            if ($alias !== '') {
                $aliases[$alias] = true;
            }
        }

        return array_map(strval(...), array_keys($aliases));
    }

    /** The keyword a D08 template holds the aliases of, or null for any other template. */
    public static function ofTemplate(string $template): ?self
    {
        return str_starts_with($template, self::TEMPLATE_PREFIX)
            ? self::tryFrom(strtoupper(substr($template, strlen(self::TEMPLATE_PREFIX))))
            : null;
    }

    public function template(): string
    {
        return self::TEMPLATE_PREFIX.strtolower($this->value);
    }
}
