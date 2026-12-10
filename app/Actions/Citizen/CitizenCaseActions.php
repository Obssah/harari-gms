<?php

namespace App\Actions\Citizen;

use App\Actions\Cases\TransitionErrors;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * What a citizen does to their own case, holding its proof (screens A17,
 * A21, A22; data-model.md §5.3; issue #68). The rules, windows and the
 * audit events are in the citizen.* functions.
 */
final class CitizenCaseActions
{
    public const APPEAL_GROUNDS = ['not_carried_out', 'unfair', 'facts_ignored', 'wrongly_closed'];

    /**
     * T19. Never appealable.
     *
     * @throws CaseNotFound|TransitionNotAllowed
     */
    public function withdraw(string $caseId, string $proof): void
    {
        $this->run('withdraw_case', fn () => DB::select('SELECT citizen.withdraw(?::uuid, ?)', [$caseId, $proof]));
    }

    /**
     * Rates the decision (A21). Returns true when the rating unlocks an
     * appeal (a score of 2 or lower, Q44); otherwise the case is closed.
     *
     * @throws CaseNotFound|TransitionNotAllowed|TransitionRefused|InvalidArgumentException
     */
    public function rate(string $caseId, string $proof, int $score, ?string $comment = null, ?string $commentLanguage = null): bool
    {
        if ($score < 1 || $score > 5) {
            throw new InvalidArgumentException('A rating is 1 to 5.');
        }

        return (bool) $this->run('rate', fn () => DB::scalar(
            'SELECT citizen.rate(?::uuid, ?, ?::smallint, ?, ?)',
            [$caseId, $proof, $score, $comment, $commentLanguage],
        ));
    }

    /**
     * Lodges the one appeal (A22): after a Poor rating (T14), or after a
     * redirected or not-accepted closure (T16).
     *
     * @throws CaseNotFound|TransitionNotAllowed|TransitionRefused|InvalidArgumentException
     */
    public function appeal(string $caseId, string $proof, string $groundsCode, ?string $grounds = null, ?string $groundsLanguage = null): void
    {
        if (! in_array($groundsCode, self::APPEAL_GROUNDS, true)) {
            throw new InvalidArgumentException("Unknown appeal grounds {$groundsCode}.");
        }

        $this->run('lodge_appeal', fn () => DB::select(
            'SELECT citizen.lodge_appeal(?::uuid, ?, ?, ?, ?)',
            [$caseId, $proof, $groundsCode, $grounds, $groundsLanguage],
        ));
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $call
     * @return T
     */
    private function run(string $action, \Closure $call): mixed
    {
        try {
            return DB::transaction($call);
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, $action);
        }
    }
}
