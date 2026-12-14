<?php

namespace App\Actions\Citizen;

use App\Actions\Cases\TransitionErrors;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Intake\Submission;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Retaliation check-ins after a case closes, with the case's proof
 * (screen A24; issue #327; LEG-45; Q124). The rules are in the citizen.*
 * functions: the filer chooses them within 30 days of closure; each comes
 * due 30, 90 and 180 days after the Addis Ababa date the case closed and
 * is answered once. A "yes" opens a follow-up case that only the
 * independent queue sees; the same receipt opens it.
 */
final class RetaliationCheckins
{
    /** @var list<int> */
    public const AFTER_DAYS = [30, 90, 180];

    public const ANSWERS = ['no', 'yes'];

    public const DESCRIPTION_MIN = 10;

    /**
     * @return list<array{after_days: int, due_on: string, open: bool, answered_at: ?string, answer: ?string, follow_up: array{case_id: string, reference: string}|null}>
     *
     * @throws CaseNotFound for an unknown case or a proof that does not open it, alike
     */
    public function list(string $caseId, string $proof): array
    {
        /** @var list<object{after_days: int, due_on: string, is_open: bool, answered_at: ?string, answer: ?string, follow_up_case_id: ?string, follow_up_reference: ?string}> $rows */
        $rows = $this->run(fn (): array => DB::select(
            'SELECT after_days, due_on::text AS due_on, is_open, answered_at, answer, follow_up_case_id, follow_up_reference
               FROM citizen.retaliation_checkins(?::uuid, ?)',
            [$caseId, $proof],
        ));

        return array_map(fn (object $row): array => [
            'after_days' => $row->after_days,
            'due_on' => $row->due_on,
            'open' => $row->is_open,
            'answered_at' => $row->answered_at,
            'answer' => $row->answer,
            'follow_up' => $row->follow_up_case_id === null || $row->follow_up_reference === null
                ? null
                : ['case_id' => $row->follow_up_case_id, 'reference' => $row->follow_up_reference],
        ], $rows);
    }

    /**
     * The last day the filer may still choose check-ins (Y-m-d, Addis
     * Ababa), or null when the case does not offer them now (issue #870;
     * Q250). citizen.retaliation_checkins_until mirrors the rules of
     * citizen.choose_retaliation_checkins, which still decides.
     *
     * @throws CaseNotFound for an unknown case or a proof that does not open it, alike
     */
    public function until(string $caseId, string $proof): ?string
    {
        /** @var string|null $until */
        $until = $this->run(fn (): mixed => DB::scalar(
            'SELECT citizen.retaliation_checkins_until(?::uuid, ?)::text',
            [$caseId, $proof],
        ));

        return $until;
    }

    /**
     * Chooses the check-ins. Returns their due dates (Y-m-d), in order.
     *
     * @return list<string>
     *
     * @throws CaseNotFound|TransitionNotAllowed
     */
    public function choose(string $caseId, string $proof): array
    {
        /** @var list<object{due_on: string}> $rows */
        $rows = $this->run(fn (): array => DB::select(
            'SELECT d::text AS due_on FROM unnest(citizen.choose_retaliation_checkins(?::uuid, ?)) AS d',
            [$caseId, $proof],
        ));

        return array_map(fn (object $row): string => $row->due_on, $rows);
    }

    /**
     * Answers a due check-in. Returns the follow-up case's id for a "yes",
     * otherwise null.
     *
     * @throws CaseNotFound|TransitionNotAllowed|InvalidArgumentException
     */
    public function answer(string $caseId, string $proof, int $afterDays, string $answer, ?string $description = null, ?string $language = null): ?string
    {
        $length = $description === null ? 0 : mb_strlen(trim($description));
        if (! in_array($afterDays, self::AFTER_DAYS, true) || ! in_array($answer, self::ANSWERS, true)
            || ($answer === 'no' && $description !== null)
            || ($answer === 'yes' && ($length < self::DESCRIPTION_MIN || $length > Submission::DESCRIPTION_MAX
                || ! in_array($language, Submission::TEXT_LANGUAGES, true)))) {
            throw new InvalidArgumentException('A check-in is answered no, or yes with what happened in 10 to 20000 characters and its language.');
        }

        /** @var string|null $followUp */
        $followUp = $this->run(fn (): mixed => DB::scalar(
            'SELECT citizen.answer_retaliation_checkin(?::uuid, ?, ?, ?, ?, ?)::text',
            [$caseId, $proof, $afterDays, $answer, $description, $language],
        ));

        return $followUp;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $call
     * @return T
     */
    private function run(Closure $call): mixed
    {
        try {
            return DB::transaction($call);
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, 'retaliation_checkin');
        }
    }
}
