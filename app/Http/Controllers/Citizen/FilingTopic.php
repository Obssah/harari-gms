<?php

namespace App\Http\Controllers\Citizen;

use App\Actions\Citizen\FilingQuestions;
use App\Http\Support\KeptWords;
use App\Support\Calendar\EthiopianCalendar;
use App\Support\Letters\LetterComposer;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use InvalidArgumentException;

/**
 * Steps 2a of filing on the citizen site (screens A07, A08; issue #866;
 * Q248): what kind of grievance it is, and the questions its category asks.
 * Both are optional: "not sure" leaves the category to staff at triage.
 *
 * Only a category with no active category under it can be picked, as the
 * database requires (Q98). With no script, a question that shows only after
 * an earlier answer says which; its answer is dropped when that answer was
 * not given, as the database checks (Q97). Changing the category forgets
 * the answers.
 */
final class FilingTopic
{
    public function kind(Request $request, FilingQuestions $questions): Response|RedirectResponse
    {
        $draft = FilingWizard::draft($request);
        if (($before = FilingWizard::before($draft, 'kind')) !== null) {
            return redirect()->route($before);
        }

        return response()->view('citizen.filing.kind', [
            'draft' => $draft,
            'categories' => $questions->categories(app()->getLocale()),
        ]);
    }

    public function saveKind(Request $request, FilingQuestions $questions): RedirectResponse
    {
        $draft = FilingWizard::draft($request);
        if (($before = FilingWizard::before($draft, 'kind')) !== null) {
            // The draft ended with the session: give back what was typed (Q266).
            KeptWords::flash($request);

            return redirect()->route($before);
        }

        /** @var array{category?: ?string} $input */
        $input = $request->validate(['category' => ['nullable', 'string', 'max:40']]);
        $chosen = (string) ($input['category'] ?? '');
        $locale = app()->getLocale();
        if ($chosen !== '' && $questions->categoryName($chosen, $locale) === null) {
            return redirect()->route('citizen.filing.kind')->withErrors(['category' => __('filing.kind.invalid')])->withInput();
        }

        $category = $chosen === '' ? null : $chosen;
        $version = $category === null ? null : $questions->questionnaire($category, $locale)['version_id'] ?? null;
        $changed = ($draft['category_id'] ?? null) !== $category || ($draft['version_id'] ?? null) !== $version;
        $draft = ['category_id' => $category, 'version_id' => $version, 'kind_done' => true] + $draft;
        if ($changed) {
            unset($draft['answers'], $draft['questions_done']);
        }
        FilingWizard::put($request, $draft);

        return redirect()->route(FilingWizard::next($draft));
    }

    public function questions(Request $request, FilingQuestions $questions, EthiopianCalendar $calendar): Response|RedirectResponse
    {
        $draft = FilingWizard::draft($request);
        if (($before = FilingWizard::before($draft, 'questions')) !== null) {
            return redirect()->route($before);
        }
        $locale = app()->getLocale();
        $questionnaire = isset($draft['category_id']) ? $questions->questionnaire($draft['category_id'], $locale) : null;
        // The category's questions changed since they were answered: answer the new ones, if any.
        if ($questionnaire === null || $questionnaire['version_id'] !== ($draft['version_id'] ?? null)) {
            $draft = ['version_id' => $questionnaire['version_id'] ?? null] + $draft;
            unset($draft['answers'], $draft['questions_done']);
            FilingWizard::put($request, $draft);
        }
        if ($questionnaire === null) {
            return redirect()->route(FilingWizard::next($draft));
        }

        $dates = [];
        foreach ($questionnaire['questions'] as $question) {
            if ($question['type'] === 'date') {
                $dates[$question['key']] = $questions->dateParts($draft['answers'][$question['key']] ?? null);
            }
        }
        $today = $calendar->toEthiopian(CarbonImmutable::now(EthiopianCalendar::timezone()));

        return response()->view('citizen.filing.questions', [
            'draft' => $draft,
            'category' => isset($draft['category_id']) ? $questions->categoryName($draft['category_id'], $locale) : null,
            'questions' => $questionnaire['questions'],
            'answers' => $draft['answers'] ?? [],
            'dates' => $dates,
            'offices' => $questions->offices($locale),
            'years' => range($today->year, $today->year - FilingWizard::YEARS_BACK),
        ]);
    }

    public function saveQuestions(Request $request, FilingQuestions $questions): RedirectResponse
    {
        $draft = FilingWizard::draft($request);
        if (($before = FilingWizard::before($draft, 'questions')) !== null) {
            // The draft ended with the session: give back what was typed (Q266).
            KeptWords::flash($request);

            return redirect()->route($before);
        }
        $locale = app()->getLocale();
        $questionnaire = isset($draft['category_id']) ? $questions->questionnaire($draft['category_id'], $locale) : null;
        if ($questionnaire === null || $questionnaire['version_id'] !== ($draft['version_id'] ?? null)) {
            return redirect()->route('citizen.filing.questions')->withErrors(['answers' => __('filing.questions.changed')]);
        }

        $read = $questions->read($questionnaire['questions'], $request->input('answers'), $questions->offices($locale));
        if ($read['errors'] !== []) {
            return redirect()->route('citizen.filing.questions')
                ->withErrors(array_map(fn (string $key): string => self::text($key), $read['errors']))
                ->withInput();
        }

        $draft = ['answers' => $read['answers'], 'questions_done' => true] + $draft;
        FilingWizard::put($request, $draft);

        return redirect()->route(FilingWizard::next($draft));
    }

    /**
     * The answers as the review lists them: each question that has one,
     * with the answer in words.
     *
     * @param  array<string, mixed>  $draft
     * @return list<array{label: string, label_lang: string, value: string, value_lang: ?string}>
     */
    public static function describe(array $draft, FilingQuestions $questions, LetterComposer $composer, string $locale): array
    {
        $answers = is_array($draft['answers'] ?? null) ? $draft['answers'] : [];
        if ($answers === [] || ! is_string($draft['category_id'] ?? null)) {
            return [];
        }
        $questionnaire = $questions->questionnaire($draft['category_id'], $locale);
        if ($questionnaire === null) {
            return [];
        }

        $offices = [];
        foreach ($questions->offices($locale) as $group) {
            foreach ($group['offices'] as $office) {
                $offices[$office['id']] = $office;
            }
        }

        $listed = [];
        foreach ($questionnaire['questions'] as $question) {
            $answer = $answers[$question['key']] ?? null;
            if ($answer === null) {
                continue;
            }
            [$value, $lang] = [is_string($answer) ? $answer : '', null];
            if (is_bool($answer)) {
                $value = self::text($answer ? 'filing.questions.yes' : 'filing.questions.no');
            } elseif ($question['type'] === 'choice') {
                foreach ($question['options'] as $option) {
                    if ($option['key'] === $answer) {
                        [$value, $lang] = [$option['label'], $option['lang']];
                    }
                }
            } elseif ($question['type'] === 'office' && isset($offices[$answer])) {
                [$value, $lang] = [$offices[$answer]['name'], $offices[$answer]['lang']];
            } elseif ($question['type'] === 'date') {
                $value = $composer->day($answer, $locale);
            }
            $listed[] = ['label' => $question['label'], 'label_lang' => $question['label_lang'], 'value' => $value, 'value_lang' => $lang];
        }

        return $listed;
    }

    private static function text(string $key): string
    {
        $text = __($key);
        if (! is_string($text)) {
            throw new InvalidArgumentException("The text {$key} is not a string.");
        }

        return $text;
    }
}
