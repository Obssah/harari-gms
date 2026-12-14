<?php

namespace App\Actions\Citizen;

use App\Actions\Directory\CitizenDirectory;
use App\Support\Calendar\EthiopianCalendar;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * The category and questions steps of filing on the citizen site (screens
 * A07, A08; issue #866; Q248), with no script:
 *
 * - the categories a filer may pick: the active tree, where only a
 *   category with no active category under it takes a case (Q98);
 * - the questions of the category's published questionnaire, each label,
 *   help and option in the first language of the visitor's chain with an
 *   approved translation, else English (Q96);
 * - the answers read from the form as the database checks them (Q97): a
 *   question shown only after an earlier answer drops its answer when that
 *   answer was not given, and a required question that is shown must be
 *   answered.
 *
 * @phpstan-type Option array{key: string, label: string, lang: string}
 * @phpstan-type Condition array{field: string, equals: string|bool, question: string, question_lang: string, answer: ?string, answer_lang: ?string}
 * @phpstan-type Question array{key: string, type: string, label: string, label_lang: string, help: ?string, help_lang: ?string, required: bool, options: list<Option>, condition: ?Condition}
 * @phpstan-type Office array{id: string, name: string, lang: string}
 * @phpstan-type OfficeGroup array{name: ?string, lang: ?string, offices: list<Office>}
 */
final class FilingQuestions
{
    /** The longest text answer the database takes. */
    public const TEXT_MAX = 2000;

    public function __construct(
        private readonly CitizenDirectory $directory,
        private readonly EthiopianCalendar $calendar,
    ) {}

    /**
     * The active category tree, in tree order, each marked whether a case
     * may be filed on it.
     *
     * @return list<array{id: string, name: string, lang: string, depth: int, leaf: bool}>
     */
    public function categories(string $locale): array
    {
        $rows = $this->directory->categories($locale);
        $parents = [];
        foreach ($rows as $row) {
            if ($row->parent_id !== null) {
                $parents[$row->parent_id] = true;
            }
        }

        $categories = [];
        foreach ($rows as $row) {
            $categories[] = ['id' => $row->id, 'name' => $row->name, 'lang' => $row->name_lang, 'depth' => $row->depth, 'leaf' => ! isset($parents[$row->id])];
        }

        return $categories;
    }

    /**
     * The category as the review names it, with its language, or null when
     * it is not offered any more.
     *
     * @return array{name: string, lang: string}|null
     */
    public function categoryName(string $categoryId, string $locale): ?array
    {
        foreach ($this->categories($locale) as $category) {
            if ($category['id'] === $categoryId && $category['leaf']) {
                return ['name' => $category['name'], 'lang' => $category['lang']];
            }
        }

        return null;
    }

    /**
     * The published questionnaire the category asks, as its version and
     * its questions, or null when it asks none.
     *
     * @return array{version_id: string, questions: list<Question>}|null
     */
    public function questionnaire(string $categoryId, string $locale): ?array
    {
        $found = $this->directory->categoryQuestionnaire($categoryId);
        if ($found === null) {
            return null;
        }
        $texts = $this->directory->questionnaireTexts($found['version_id'], $locale);
        $text = function (string $key, mixed $english) use ($texts): ?array {
            if (isset($texts[$key])) {
                return $texts[$key];
            }

            return is_string($english) ? ['text' => $english, 'lang' => 'en'] : null;
        };

        $fields = is_array($found['schema']['fields'] ?? null) ? $found['schema']['fields'] : [];
        $questions = [];
        foreach ($fields as $field) {
            if (! is_array($field) || ! is_string($field['key'] ?? null) || ! is_string($field['type'] ?? null)) {
                continue;
            }
            $key = $field['key'];
            $label = $text($key.'.label', $field['label'] ?? $key) ?? ['text' => $key, 'lang' => 'en'];
            $help = $text($key.'.help', $field['help'] ?? null);

            $options = [];
            foreach (is_array($field['options'] ?? null) ? $field['options'] : [] as $option) {
                if (is_array($option) && is_string($option['key'] ?? null)) {
                    $optionText = $text($key.'.option.'.$option['key'], $option['label'] ?? $option['key']) ?? ['text' => $option['key'], 'lang' => 'en'];
                    $options[] = ['key' => $option['key'], 'label' => $optionText['text'], 'lang' => $optionText['lang']];
                }
            }

            $questions[] = [
                'key' => $key,
                'type' => $field['type'],
                'label' => $label['text'],
                'label_lang' => $label['lang'],
                'help' => $help['text'] ?? null,
                'help_lang' => $help['lang'] ?? null,
                'required' => ($field['required'] ?? false) === true,
                'options' => $options,
                'condition' => self::condition($field['show_if'] ?? null, $questions),
            ];
        }

        return ['version_id' => $found['version_id'], 'questions' => $questions];
    }

    /**
     * The active offices for an "office" question, grouped by woreda, the
     * regional offices first (their group has no name).
     *
     * @return list<OfficeGroup>
     */
    public function offices(string $locale): array
    {
        $groups = [];
        foreach ($this->directory->offices($locale) as $row) {
            $group = $row->woreda_id ?? '';
            $groups[$group] ??= ['name' => $row->woreda_name, 'lang' => $row->woreda_name_lang, 'offices' => []];
            $groups[$group]['offices'][] = ['id' => $row->id, 'name' => $row->name, 'lang' => $row->name_lang];
        }

        return array_values($groups);
    }

    /**
     * The answers in the form, as the case will carry them, and what is
     * wrong with them by field name ("answers.<key>"), as translation keys.
     *
     * @param  list<Question>  $questions
     * @param  list<OfficeGroup>  $offices
     * @return array{answers: array<string, string|bool>, errors: array<string, string>}
     */
    public function read(array $questions, mixed $given, array $offices): array
    {
        $given = is_array($given) ? $given : [];
        $officeIds = [];
        foreach ($offices as $group) {
            foreach ($group['offices'] as $office) {
                $officeIds[$office['id']] = true;
            }
        }

        $answers = [];
        $errors = [];
        foreach ($questions as $question) {
            $key = $question['key'];
            $condition = $question['condition'];
            if ($condition !== null && ($answers[$condition['field']] ?? null) !== $condition['equals']) {
                continue;
            }

            $raw = $given[$key] ?? null;
            $value = null;
            $problem = null;
            switch ($question['type']) {
                case 'choice':
                    $chosen = is_string($raw) ? $raw : '';
                    if ($chosen !== '') {
                        in_array($chosen, array_column($question['options'], 'key'), true) ? $value = $chosen : $problem = 'filing.questions.invalid';
                    }
                    break;
                case 'yes_no':
                    $value = match ($raw) {
                        'yes' => true,
                        'no' => false,
                        default => null,
                    };
                    break;
                case 'office':
                    $chosen = is_string($raw) ? $raw : '';
                    if ($chosen !== '') {
                        isset($officeIds[$chosen]) ? $value = $chosen : $problem = 'filing.questions.invalid';
                    }
                    break;
                case 'date':
                    [$value, $problem] = $this->date($raw);
                    break;
                default:
                    $written = is_string($raw) ? trim($raw) : '';
                    if ($written !== '') {
                        mb_strlen($written) <= self::TEXT_MAX ? $value = $written : $problem = 'filing.questions.too_long';
                    }
            }

            if ($problem !== null) {
                $errors['answers.'.$key] = $problem;
            } elseif ($value !== null) {
                $answers[$key] = $value;
            } elseif ($question['required']) {
                $errors['answers.'.$key] = 'filing.questions.required';
            }
        }

        return ['answers' => $answers, 'errors' => $errors];
    }

    /**
     * An Ethiopian date answer as its three parts, for the form.
     *
     * @return array{day: ?int, month: ?int, year: ?int}
     */
    public function dateParts(mixed $answer): array
    {
        if (! is_string($answer) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $answer) !== 1) {
            return ['day' => null, 'month' => null, 'year' => null];
        }
        $date = $this->calendar->toEthiopian(new DateTimeImmutable($answer));

        return ['day' => $date->day, 'month' => $date->month, 'year' => $date->year];
    }

    /**
     * A date answer from its three Ethiopian parts: all or none, a real
     * day, not after today in Addis Ababa; as YYYY-MM-DD.
     *
     * @return array{0: ?string, 1: ?string} the date and the problem's translation key
     */
    private function date(mixed $raw): array
    {
        $parts = is_array($raw) ? [$raw['day'] ?? null, $raw['month'] ?? null, $raw['year'] ?? null] : [null, null, null];
        $parts = array_map(fn (mixed $part): ?int => is_string($part) && preg_match('/^\d{1,4}$/', $part) === 1 ? (int) $part : null, $parts);
        $given = count(array_filter($parts, fn (?int $part): bool => $part !== null));
        if ($given === 0) {
            return [null, null];
        }

        try {
            [$day, $month, $year] = $parts;
            if ($day === null || $month === null || $year === null || $month < 1 || $month > 13 || $day < 1 || $day > EthiopianCalendar::daysInMonth($year, $month)) {
                throw new InvalidArgumentException('Not a whole Ethiopian date.');
            }
            $date = $this->calendar->toGregorian($year, $month, $day)->format('Y-m-d');
        } catch (InvalidArgumentException) {
            return [null, 'filing.where.date_invalid'];
        }

        if ($date > CarbonImmutable::now(EthiopianCalendar::timezone())->format('Y-m-d')) {
            return [null, 'filing.where.date_future'];
        }

        return [$date, null];
    }

    /**
     * The show-if of a question, with the earlier question and the answer it
     * waits for, as the page names them.
     *
     * @param  list<Question>  $earlier
     * @return Condition|null
     */
    private static function condition(mixed $showIf, array $earlier): ?array
    {
        if (! is_array($showIf) || ! is_string($showIf['field'] ?? null) || ! (is_string($showIf['equals'] ?? null) || is_bool($showIf['equals'] ?? null))) {
            return null;
        }
        foreach ($earlier as $question) {
            if ($question['key'] !== $showIf['field']) {
                continue;
            }
            [$answer, $lang] = [null, null];
            foreach ($question['options'] as $option) {
                if ($option['key'] === $showIf['equals']) {
                    [$answer, $lang] = [$option['label'], $option['lang']];
                }
            }

            return [
                'field' => $showIf['field'],
                'equals' => $showIf['equals'],
                'question' => $question['label'],
                'question_lang' => $question['label_lang'],
                'answer' => $answer,
                'answer_lang' => $lang,
            ];
        }

        return null;
    }
}
