<?php

namespace App\Actions\Messaging;

use App\Domain\Cases\PublicStage;
use App\Domain\Messaging\TemplateProblem;
use App\Domain\Sms\SmsKeyword;
use App\Support\Calendar\EthiopianCalendar;
use App\Support\Locale\Locales;
use App\Support\Messaging\SmsReplyRenderer;
use App\Support\Messaging\TemplateLinter;
use App\Support\Messaging\TemplateTexts;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use JsonException;

/**
 * Lints the outside notice texts of the language files in every locale
 * (issue #186; notifications.md §5.2, §10 rule 1), then every approved
 * template (D08; issue #266) against the English in force, so a name added
 * to the deny-list later shows on a text already approved. The deny-list is the
 * reference data that exists now: the names of woredas, kebeles, offices,
 * units, referral destinations and categories (issue #254), with their
 * approved translations, and the fixed words of §5.2 with their approved
 * glossary terms. State labels join it when they exist. The letter texts
 * (issue #274) are checked for their variables only (TemplateLinter).
 */
final class LintNoticeTemplates
{
    /** The fixed words of §5.2 in English; their glossary terms give the other locales. */
    public const DENIED_WORDS = ['decision', 'appeal', 'rejected', 'investigation', 'official'];

    /** The stand-in host name length while no citizen host is configured (Q62). */
    public const ASSUMED_HOST_LENGTH = 24;

    /** The longest notice tag (cases.new_notice_tag: 4 characters). */
    public const LONGEST_TAG = 'WWWW';

    /** The longest count in a staff alert (Q70). */
    public const LONGEST_COUNT = '99999';

    /** A receipt as the copy shows it (ReceiptCode::display: 4 groups of 4 and the check character). */
    public const LONGEST_RECEIPT = 'WWWW-WWWW-WWWW-WWWW-W';

    /** A phone OTP code is always 6 digits (notifications.md §9). */
    public const LONGEST_CODE = '999999';

    /** A hotline number is at most 10 digits (config.hotlines). */
    public const LONGEST_HOTLINE = '9999999999';

    /** The PIN of a filing by text is always 6 digits (FileBySms::pin). */
    public const LONGEST_PIN = '999999';

    /** @var array<string, string>|null the longest public stage label by locale, worked out once (Q294) */
    private static ?array $longestStage = null;

    /** @var array<string, string>|null the longest expected date by locale, worked out once (Q294) */
    private static ?array $longestDate = null;

    /**
     * @return list<array{template: string, locale: string, source: string, problem: TemplateProblem, detail: string}>
     *                                                                                                                 source: "lang" for the language file, "v<n>" for an approved template
     *
     * @throws JsonException when a language file is not JSON
     */
    public function handle(?string $langPath = null, ?string $citizenHost = null): array
    {
        $linter = $this->linter($citizenHost);

        $texts = [];
        foreach (Locales::all() as $locale) {
            $texts[$locale] = $this->strings(($langPath ?? lang_path())."/{$locale}.json");
        }

        $problems = [];
        foreach (TemplateTexts::KEYS as $template => $key) {
            $english = $texts['en'][$key] ?? '';
            foreach ($texts as $locale => $strings) {
                foreach ($linter->lint($template, $locale, $strings[$key] ?? '', $english) as $found) {
                    $problems[] = ['template' => $template, 'locale' => $locale, 'source' => 'lang'] + $found;
                }
            }
        }

        /** @var list<object{template: string, locale: string, version: int, text: string}> $approved */
        $approved = DB::select("SELECT template, locale, version, text FROM config.message_templates WHERE status = 'approved' ORDER BY template, locale");
        $english = [];
        foreach ($approved as $row) {
            if ($row->locale === 'en') {
                $english[$row->template] = $row->text;
            }
        }
        foreach ($approved as $row) {
            $key = TemplateTexts::KEYS[$row->template] ?? '';
            $source = $english[$row->template] ?? $texts['en'][$key] ?? '';
            foreach ($linter->lint($row->template, $row->locale, $row->text, $row->locale === 'en' ? $row->text : $source) as $found) {
                $problems[] = ['template' => $row->template, 'locale' => $row->locale, 'source' => 'v'.$row->version] + $found;
            }
        }

        return $problems;
    }

    /**
     * The linter with today's deny-list and the longest variable values,
     * also used when a template is saved or approved (D08; issue #264).
     */
    public function linter(?string $citizenHost = null): TemplateLinter
    {
        $host = $citizenHost ?? (string) config('gms.citizen_host');

        return new TemplateLinter($this->deniedWords(), [
            'tag' => self::LONGEST_TAG,
            'site' => $host !== '' ? $host : str_repeat('w', self::ASSUMED_HOST_LENGTH),
            'count' => self::LONGEST_COUNT,
            'receipt' => self::LONGEST_RECEIPT,
            'code' => self::LONGEST_CODE,
            'hotline' => self::LONGEST_HOTLINE,
            'pin' => self::LONGEST_PIN,
            'languages' => SmsReplyRenderer::menu(),
            'stage' => self::longestStage(),
            'date' => self::longestDate(),
        ], $this->aliasesInUse());
    }

    /**
     * The approved keyword aliases of every language, normalised, and the
     * templates that hold each (part d2; Q295).
     *
     * @return array<string, list<string>>
     */
    private function aliasesInUse(): array
    {
        /** @var list<object{template: string, text: string}> $rows */
        $rows = DB::select("SELECT template, text FROM config.message_templates WHERE status = 'approved' AND template LIKE 'sms.keyword.%'");
        $aliases = [];
        foreach ($rows as $row) {
            foreach (SmsKeyword::aliasesIn($row->text) as $alias) {
                $aliases[$alias][$row->template] = true;
            }
        }

        return array_map(fn (array $templates): array => array_map(strval(...), array_keys($templates)), $aliases);
    }

    /**
     * The longest label of a public stage in each language, down its
     * fallback, as a status reply by text gives it.
     *
     * @return array<string, string>
     */
    public static function longestStage(): array
    {
        if (self::$longestStage === null) {
            $longest = [];
            foreach (Locales::all() as $locale) {
                $longest[$locale] = '';
                foreach (PublicStage::cases() as $stage) {
                    $label = __("track.stage.{$stage->value}", [], $locale);
                    if (mb_strlen($label) > mb_strlen($longest[$locale])) {
                        $longest[$locale] = $label;
                    }
                }
            }
            self::$longestStage = $longest;
        }

        return self::$longestStage;
    }

    /**
     * The longest expected date a status reply by text gives in each
     * language: one year of days, in either calendar.
     *
     * @return array<string, string>
     */
    public static function longestDate(): array
    {
        if (self::$longestDate === null) {
            $calendar = app(EthiopianCalendar::class);
            $longest = array_fill_keys(Locales::all(), '');
            $day = CarbonImmutable::parse('2026-09-11 12:00:00');
            for ($i = 0; $i < 366; $i++, $day = $day->addDay()) {
                foreach ([EthiopianCalendar::ETHIOPIAN, EthiopianCalendar::GREGORIAN] as $only) {
                    foreach (Locales::all() as $locale) {
                        $date = $calendar->format($day, $locale, only: $only);
                        if (mb_strlen($date) > mb_strlen($longest[$locale])) {
                            $longest[$locale] = $date;
                        }
                    }
                }
            }
            self::$longestDate = $longest;
        }

        return self::$longestDate;
    }

    /** @return list<string> */
    private function deniedWords(): array
    {
        /** @var list<object{word: string}> $rows */
        $rows = DB::select(
            "SELECT name AS word FROM directory.woredas
             UNION SELECT name FROM directory.kebeles
             UNION SELECT name FROM directory.offices
             UNION SELECT name FROM directory.units
             UNION SELECT name FROM directory.referral_destinations
             UNION SELECT name FROM config.categories
             UNION SELECT r.text FROM config.reference_translations r
               WHERE r.status = 'approved' AND r.field = 'name'
                 AND r.entity_table IN ('directory.woredas', 'directory.kebeles', 'directory.offices', 'directory.units', 'directory.referral_destinations', 'config.categories')
             UNION SELECT t.term FROM config.glossary_terms t JOIN config.glossary_entries e ON e.id = t.entry_id
               WHERE e.active AND t.status = 'approved' AND lower(e.english) = ANY (?::text[])",
            ['{'.implode(',', self::DENIED_WORDS).'}'],
        );

        return [...self::DENIED_WORDS, ...array_map(fn (object $row): string => $row->word, $rows)];
    }

    /**
     * @return array<string, string>
     *
     * @throws JsonException
     */
    private function strings(string $file): array
    {
        if (! is_file($file)) {
            return [];
        }
        $strings = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);

        return is_array($strings) ? array_map('strval', array_filter($strings, 'is_string')) : [];
    }
}
