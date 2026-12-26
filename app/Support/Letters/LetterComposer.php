<?php

namespace App\Support\Letters;

use App\Support\Calendar\EthiopianCalendar;
use App\Support\Messaging\TemplateTexts;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Composes the content of a letter from the facts of its decision
 * (cases.letter_facts; C15, E04; notifications.md §8; issue #274; Q103).
 *
 * The content is what is frozen and hashed when the letter is issued: the
 * case reference, the kind, the letter's language, the day of the decision,
 * that day as the letter writes it (Ethiopian date, Gregorian beside it),
 * and the paragraphs. Each paragraph says the language it is in: the fixed
 * texts come from the D08 templates in force down the fallback chain
 * (har → am → en; om → en), and what the office wrote (an explanation,
 * reasons, a corrective action) is kept as written, in its own language.
 * No staff name is ever in a letter.
 */
final class LetterComposer
{
    /** The language file key of each letter template. */
    public const KEYS = [
        'letter.opening' => 'letter.opening',
        'letter.t4.redirected' => 'letter.t4.redirected',
        'letter.t4.referral_hours' => 'letter.t4.referral_hours',
        'letter.t4.not_accepted' => 'letter.t4.not_accepted',
        'letter.t12' => 'letter.t12',
        'letter.t12.corrective_action' => 'letter.t12.corrective_action',
        'letter.t17' => 'letter.t17',
        'letter.t18' => 'letter.t18',
        'letter.t20' => 'letter.t20',
        'letter.reasons' => 'letter.reasons',
        'letter.appeal_by' => 'letter.appeal_by',
        'letter.rate_by' => 'letter.rate_by',
        'letter.closing' => 'letter.closing',
    ];

    /** The variables of each letter template (in step with config.message_template_variables). */
    public const VARIABLES = [
        'letter.opening' => ['date', 'reference'],
        'letter.t4.redirected' => ['contact', 'referral'],
        'letter.t4.referral_hours' => ['hours'],
        'letter.t4.not_accepted' => [],
        'letter.t12' => [],
        'letter.t12.corrective_action' => [],
        'letter.t17' => [],
        'letter.t18' => [],
        'letter.t20' => [],
        'letter.reasons' => [],
        'letter.appeal_by' => ['date'],
        'letter.rate_by' => ['date'],
        'letter.closing' => [],
    ];

    /**
     * The templates each kind of letter is made from, in the order compose()
     * uses them; a letter uses those its facts call for (a T4 letter either
     * the redirection, with its hours, or the refusal). Shown on the case
     * page's letters (screen C15; issue #1201).
     */
    public const TEMPLATES = [
        't4' => ['letter.opening', 'letter.t4.redirected', 'letter.t4.referral_hours', 'letter.t4.not_accepted', 'letter.reasons', 'letter.appeal_by', 'letter.closing'],
        't12' => ['letter.opening', 'letter.t12', 'letter.t12.corrective_action', 'letter.rate_by', 'letter.closing'],
        't17' => ['letter.opening', 'letter.t17', 'letter.reasons', 'letter.closing'],
        't18' => ['letter.opening', 'letter.t18', 'letter.reasons', 'letter.closing'],
        't20' => ['letter.opening', 'letter.t20', 'letter.closing'],
    ];

    public function __construct(private readonly TemplateTexts $texts, private readonly EthiopianCalendar $calendar) {}

    /**
     * The variables the templates of a kind of letter fill, each once, in order.
     *
     * @return list<string>
     */
    public static function variables(string $kind): array
    {
        $variables = [];
        foreach (self::TEMPLATES[$kind] ?? [] as $template) {
            array_push($variables, ...self::VARIABLES[$template]);
        }

        return array_values(array_unique($variables));
    }

    /**
     * @param  array<string, mixed>  $facts  as cases.letter_facts gives them
     * @return array{reference: string, kind: string, locale: string, dated: string, date_text: string, paragraphs: list<array{text: string, lang: string}>}
     */
    public function compose(array $facts, ?string $locale = null): array
    {
        $kind = self::string($facts, 'kind');
        $locale ??= self::string($facts, 'locale');
        $caseLocale = self::string($facts, 'locale');
        $reference = self::string($facts, 'reference');
        $dated = self::string($facts, 'dated');

        $paragraphs = [$this->fixed('letter.opening', $locale, ['reference' => $reference, 'date' => $this->day($dated, $locale)])];

        switch ($kind) {
            case 't4':
                // Only a redirection has a referral (CHECK early_closures_referral).
                $referral = $facts['referral'] ?? null;
                if (is_array($referral)) {
                    $paragraphs[] = $this->fixed('letter.t4.redirected', $locale, [
                        'referral' => self::string($referral, 'name'),
                        'contact' => self::string($referral, 'contact'),
                    ]);
                    if (is_string($referral['hours'] ?? null)) {
                        $paragraphs[] = $this->fixed('letter.t4.referral_hours', $locale, ['hours' => $referral['hours']]);
                    }
                } else {
                    $paragraphs[] = $this->fixed('letter.t4.not_accepted', $locale);
                }
                $this->written($paragraphs, $facts['explanation'] ?? null, $caseLocale, 'letter.reasons', $locale);
                $paragraphs[] = $this->fixed('letter.appeal_by', $locale, ['date' => $this->day(self::string($facts, 'appeal_by'), $locale)]);
                break;
            case 't12':
                $paragraphs[] = $this->fixed('letter.t12', $locale);
                $this->written($paragraphs, $facts['explanation'] ?? null, $caseLocale, null, $locale);
                $this->written($paragraphs, $facts['corrective_action'] ?? null, $caseLocale, 'letter.t12.corrective_action', $locale);
                $paragraphs[] = $this->fixed('letter.rate_by', $locale, ['date' => $this->day(self::string($facts, 'rate_by'), $locale)]);
                break;
            case 't17':
            case 't18':
                $paragraphs[] = $this->fixed("letter.{$kind}", $locale);
                $reasonsLanguage = is_string($facts['reasons_language'] ?? null) ? $facts['reasons_language'] : $caseLocale;
                $this->written($paragraphs, $facts['reasons'] ?? null, $reasonsLanguage, 'letter.reasons', $locale);
                break;
            case 't20':
                $paragraphs[] = $this->fixed('letter.t20', $locale);
                break;
            default:
                throw new InvalidArgumentException("No letter of kind {$kind}.");
        }

        $paragraphs[] = $this->fixed('letter.closing', $locale);

        return [
            'reference' => $reference,
            'kind' => $kind,
            'locale' => $locale,
            'dated' => $dated,
            'date_text' => $this->day($dated, $locale),
            'paragraphs' => $paragraphs,
        ];
    }

    /**
     * @param  array<string, string>  $values
     * @return array{text: string, lang: string}
     */
    private function fixed(string $template, string $locale, array $values = []): array
    {
        $entry = $this->texts->entry($template, $locale);

        return ['text' => TemplateTexts::fill($entry['text'], $values), 'lang' => $entry['locale']];
    }

    /**
     * What the office wrote, as written, after its heading if it has one.
     *
     * @param  list<array{text: string, lang: string}>  $paragraphs
     */
    private function written(array &$paragraphs, mixed $text, string $language, ?string $heading, string $locale): void
    {
        if (! is_string($text) || trim($text) === '') {
            return;
        }
        if ($heading !== null) {
            $paragraphs[] = $this->fixed($heading, $locale);
        }
        $paragraphs[] = ['text' => $text, 'lang' => $language];
    }

    /** A local day (YYYY-MM-DD) as a letter writes it: the Ethiopian date, the Gregorian date beside it. */
    public function day(string $day, string $locale): string
    {
        $date = CarbonImmutable::createFromFormat('!Y-m-d', $day, EthiopianCalendar::timezone())
            ?: throw new InvalidArgumentException("Not a day: {$day}.");

        return __('calendar.dual', [
            'primary' => $this->calendar->formatEthiopian($date, $locale),
            'secondary' => $this->calendar->formatGregorian($date, $locale),
        ], $locale);
    }

    /** @param array<mixed> $facts */
    private static function string(array $facts, string $key): string
    {
        $value = $facts[$key] ?? null;
        if (! is_string($value) || $value === '') {
            throw new InvalidArgumentException("The letter facts have no {$key}.");
        }

        return $value;
    }
}
