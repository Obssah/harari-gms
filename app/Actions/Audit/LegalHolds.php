<?php

namespace App\Actions\Audit;

use App\Domain\Audit\LegalHoldAlreadyReleased;
use App\Domain\Audit\LegalHoldNotFound;
use App\Domain\Audit\LegalHoldReason;
use App\Domain\Audit\LegalHoldRefused;
use App\Domain\Audit\LegalHoldScope;
use App\Models\StaffUser;
use App\Support\Auth\StepUpRequired;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Placing and lifting legal holds (issue #82; data-model.md §9; Q47).
 *
 * - A DPO places a hold on one case, on every case of one lead office, or
 *   on all cases.
 * - A DPO or an auditor who did not place it lifts it.
 * - Both need a fresh step-up grant: PLACE_ACTION or RELEASE_ACTION, on
 *   the held case, or on no case for a wider hold.
 * - Both are audited by the database functions, with the staff IP.
 */
final class LegalHolds
{
    public const PLACE_ACTION = 'legal_hold.place';

    public const RELEASE_ACTION = 'legal_hold.release';

    /**
     * @return string the hold's id
     *
     * @throws LegalHoldRefused|LegalHoldNotFound|StepUpRequired|InvalidArgumentException
     */
    public function place(StaffUser $user, LegalHoldScope $scope, ?string $target, LegalHoldReason $reasonCode, string $reason, ?string $sourceIp = null): string
    {
        if (($scope === LegalHoldScope::All) !== ($target === null)) {
            throw new InvalidArgumentException('A case or office hold names its case or office; a hold on all cases names none.');
        }

        $caseId = $scope === LegalHoldScope::Case ? $target : null;
        $officeId = $scope === LegalHoldScope::Office ? $target : null;

        return (string) $this->run($user, self::PLACE_ACTION, $caseId, fn () => DB::scalar(
            'SELECT audit.place_legal_hold(?, ?::uuid, ?::uuid, ?, ?, ?::inet)',
            [$scope->value, $caseId, $officeId, $reasonCode->value, $reason, $sourceIp],
        ));
    }

    /**
     * @param  string|null  $caseId  the held case, for a case hold: the step-up grant is for it
     *
     * @throws LegalHoldRefused|LegalHoldNotFound|LegalHoldAlreadyReleased|StepUpRequired|InvalidArgumentException
     */
    public function release(StaffUser $user, string $holdId, ?string $caseId, string $reason, ?string $sourceIp = null): void
    {
        $this->run($user, self::RELEASE_ACTION, $caseId, fn () => DB::select(
            'SELECT audit.release_legal_hold(?::uuid, ?, ?::inet)',
            [$holdId, $reason, $sourceIp],
        ));
    }

    public function caseOnHold(string $caseId): bool
    {
        return (bool) DB::scalar('SELECT audit.case_on_hold(?::uuid)', [$caseId]);
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $call
     * @return T
     */
    private function run(StaffUser $user, string $stepUpAction, ?string $caseId, \Closure $call): mixed
    {
        try {
            return StaffContext::run($user->id, $call);
        } catch (QueryException $e) {
            throw self::map($e, $stepUpAction, $caseId);
        }
    }

    private static function map(QueryException $e, string $stepUpAction, ?string $caseId): Throwable
    {
        $message = (string) ($e->errorInfo[2] ?? $e->getMessage());

        return match ($e->getCode()) {
            'P0002', '23503' => new LegalHoldNotFound('No such case or legal hold.', previous: $e),
            '55000' => new LegalHoldAlreadyReleased('This legal hold was already lifted.', previous: $e),
            '22023', '23514', '22P02' => new InvalidArgumentException('The legal hold is incomplete.', previous: $e),
            '42501' => str_contains($message, 'step-up required')
                ? new StepUpRequired($stepUpAction, $caseId)
                : new LegalHoldRefused('This person may not do this.', previous: $e),
            default => $e,
        };
    }
}
