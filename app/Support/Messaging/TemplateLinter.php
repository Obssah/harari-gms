<?php

namespace App\Support\Messaging;

use App\Domain\Messaging\TemplateProblem;
use App\Domain\Sms\SmsKeyword;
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
 *    values. Latin (om, en): GSM-7 only, at most 153 septets; but a Latin
 *    text whose variables bring in other letters (the language menu of a
 *    reply by text, in each language's own script) is sent in UCS-2, so it
 *    is held to 67 code units instead (Q294).
 * 3. No word of the deny-list, case aside: as a whole word in Latin script,
 *    anywhere in Ethiopic script, where words take prefixes and suffixes.
 *    Not for a status reply by text, given only for the right receipt and
 *    PIN, which names the stage as the tracking page does (ADR-0036 point
 *    5; Q294).
 * 4. The same placeholders as the English source.
 * 5. No web or email address of its own (issue #1052; Q299): a phone
 *    turns one in a text into a link, so the only address a notice may
 *    carry is the GMS site's, through :site. A text that names another
 *    address, or this one written out, could send a citizen to a copy
 *    of the site.
 *
 * A letter template (issue #274) is content, not an outside text: it is
 * read after receipt + PIN, never sent by SMS, so only rules 1 and 4 apply.
 *
 * A keyword template (sms.keyword.*; part d2; Q295) is never sent: it
 * lists the words that mean a keyword in its language. Each must be one
 * word of 2 to 20 letters, not a Latin keyword other than its own, and not
 * an alias of another keyword in any language.
 */
final class TemplateLinter
{
    public const ETHIOPIC_LIMIT = 67;

    public const LATIN_LIMIT = 153;

    public const ETHIOPIC_LOCALES = ['am', 'har'];

    /** The replies that may take more than one message: a filing by text cut at 1000 characters, which must give the receipt, the PIN and the website at once (ADR-0036 point 4; Q294). */
    public const PARTS = ['sms.reply.filed_cut' => 2];

    /** The replies by text given only for the right receipt and PIN, which may name the stage and the decision date (ADR-0036 point 5). */
    public const AFTER_PROOF = ['sms.reply.status', 'sms.reply.status_by'];

    /** The variables each template may use (§5.1; the host name from #148; the receipt copy from #362; the OTP from #372; the letters from #274; the replies of the short code from #1022). */
    public const VARIABLES = [
        'citizen.notice.generic' => ['tag', 'site'],
        'citizen.notice.discreet' => ['tag'],
        'citizen.receipt_copy' => ['receipt'],
        'citizen.otp' => ['code'],
        'staff.alert' => ['count'],
        'sms.reply.help' => ['hotline', 'site'],
        'sms.reply.help_site' => ['site'],
        'sms.reply.status' => ['site', 'stage'],
        'sms.reply.status_by' => ['date', 'site', 'stage'],
        'sms.reply.status_refused' => [],
        'sms.reply.status_locked' => ['site'],
        'sms.reply.status_many' => ['site'],
        'sms.reply.stopped' => ['site'],
        'sms.reply.file_menu' => ['languages'],
        'sms.reply.file_ask' => ['site'],
        'sms.reply.file_limit' => ['site'],
        'sms.reply.filed' => ['pin', 'receipt'],
        'sms.reply.filed_cut' => ['pin', 'receipt', 'site'],
        'sms.reply.call_queued' => ['site'],
        'sms.keyword.gms' => [],
        'sms.keyword.status' => [],
        'sms.keyword.call' => [],
        'sms.keyword.help' => [],
        'sms.keyword.stop' => [],
    ] + LetterComposer::VARIABLES;

    /** A web address: a scheme, "//" or "www.", an email address, or a host name ending in a top-level domain (rule 5). */
    private const WEB_ADDRESS = '~(?<![A-Za-z0-9@/.-])(?:(?:https?|ftps?|sftp|file|data|javascript|vbscript|mailto|tel|sms|intent|blob|wss?):\S+|//\S+|www\.\S+|[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)+|(?:[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?\.)+[a-z]{2,24}(?![A-Za-z0-9-])(?:/\S*)?)~';

    /** The GSM 03.38 basic character set, one septet each. */
    private const GSM_BASIC = "@£\$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !\"#¤%&'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà";

    /** The GSM 03.38 extension table, two septets each (escape and character). */
    private const GSM_EXTENSION = "\f^{}\\[~]|€";

    /** @var list<string> */
    private readonly array $deniedWords;

    /**
     * @param  list<string>  $deniedWords
     * @param  array<string, string|array<string, string>>  $longestValues  the longest value of each variable, by name, or by name and locale
     * @param  array<string, list<string>>  $aliasesInUse  the approved keyword aliases, normalised, and the templates that hold each
     */
    public function __construct(array $deniedWords, private readonly array $longestValues, private readonly array $aliasesInUse = [])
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

        $keyword = SmsKeyword::ofTemplate($template);
        if ($keyword !== null) {
            return [...$problems, ...$this->aliasProblems($keyword, $text)];
        }

        $rendered = $this->render($text, $allowed, $locale);
        $parts = self::PARTS[$template] ?? 1;
        [, $foreignInText] = self::septets((string) preg_replace('/:[A-Za-z_]+/', '', $text));
        [$septets, $foreign] = self::septets($rendered);
        if (in_array($locale, self::ETHIOPIC_LOCALES, true) || ($foreignInText === [] && $foreign !== [])) {
            $units = intdiv(strlen((string) mb_convert_encoding($rendered, 'UTF-16LE', 'UTF-8')), 2);
            if ($units > $parts * self::ETHIOPIC_LIMIT) {
                $problems[] = ['problem' => TemplateProblem::TooLong, 'detail' => "{$units} > ".($parts * self::ETHIOPIC_LIMIT)];
            }
        } else {
            if ($foreign !== []) {
                $problems[] = ['problem' => TemplateProblem::NotGsm, 'detail' => implode(' ', $foreignInText)];
            }
            if ($septets > $parts * self::LATIN_LIMIT) {
                $problems[] = ['problem' => TemplateProblem::TooLong, 'detail' => "{$septets} > ".($parts * self::LATIN_LIMIT)];
            }
        }

        foreach (self::webAddresses($text) as $address) {
            $problems[] = ['problem' => TemplateProblem::WebAddress, 'detail' => $address];
        }

        if (in_array($template, self::AFTER_PROOF, true)) {
            return $problems;
        }

        $bare = (string) preg_replace('/:[A-Za-z_]+/', ' ', $text);
        foreach ($this->deniedWords as $word) {
            if (self::contains($bare, $word)) {
                $problems[] = ['problem' => TemplateProblem::DeniedWord, 'detail' => $word];
            }
        }

        return $problems;
    }

    /**
     * @return list<array{problem: TemplateProblem, detail: string}>
     */
    private function aliasProblems(SmsKeyword $keyword, string $text): array
    {
        $problems = [];
        foreach (SmsKeyword::aliasesIn($text) as $alias) {
            if (preg_match('/^[\pL\pM]{2,20}$/u', $alias) !== 1) {
                $problems[] = ['problem' => TemplateProblem::BadAlias, 'detail' => $alias];

                continue;
            }
            $latin = SmsKeyword::tryFrom($alias);
            if ($latin !== null && $latin !== $keyword) {
                $problems[] = ['problem' => TemplateProblem::AliasTaken, 'detail' => "{$alias} {$latin->value}"];

                continue;
            }
            foreach ($this->aliasesInUse[$alias] ?? [] as $other) {
                if ($other !== $keyword->template()) {
                    $problems[] = ['problem' => TemplateProblem::AliasTaken, 'detail' => "{$alias} {$other}"];
                }
            }
        }

        return $problems;
    }

    /**
     * The web addresses written in a text, outside its placeholders: a
     * known scheme (http, https, ftp, file, data, javascript and the
     * like), "//", "www.", an email address, or a host name of
     * dot-separated Latin labels that ends in a top-level domain of two or
     * more small Latin letters, such as "gms.example.et" ("xn--" names
     * included). A word glued in front in another script, as an Ethiopic
     * prefix is, is not part of the address.
     *
     * @return list<string>
     */
    public static function webAddresses(string $text): array
    {
        // Both as written and without the placeholders: ":alert" in "javascript:alert(1)" reads as one.
        preg_match_all(self::WEB_ADDRESS, $text, $written);
        preg_match_all(self::WEB_ADDRESS, (string) preg_replace('/:[A-Za-z_]+/', ' ', $text), $bare);

        return array_values(array_unique(array_map(fn (string $m): string => rtrim($m, '.,;:!?)'), [...$written[0], ...$bare[0]])));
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
    private function render(string $text, array $allowed, string $locale): string
    {
        $values = [];
        foreach ($allowed as $name) {
            $value = $this->longestValues[$name] ?? throw new InvalidArgumentException("No longest value for :{$name}.");
            $values[":{$name}"] = is_array($value)
                ? ($value[$locale] ?? throw new InvalidArgumentException("No longest value for :{$name} in {$locale}."))
                : $value;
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
