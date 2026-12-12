<?php

namespace App\Actions\Cases;

use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use DateTimeInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A supervisor or the queue handler decides an officer's hold request
 * (staff-console-map.md T9 "ApproveHold"; issue #364; Q142), never the
 * person who asked. Approving places the hold with the requested review
 * date, or a new one; declining needs a reason the citizen never sees.
 * The rules are in cases.decide_hold_request.
 */
final class DecideHoldRequest
{
    /**
     * @param  DateTimeInterface|null  $reviewOn  a new review date, or null for the one asked for
     * @return string the hold's id
     *
     * @throws CaseNotFound|TransitionNotAllowed|TransitionRefused|InvalidArgumentException
     */
    public function approve(StaffUser $user, string $requestId, ?DateTimeInterface $reviewOn = null, ?string $sourceIp = null): string
    {
        return (string) $this->decide($user, $requestId, true, $reviewOn?->format('Y-m-d'), null, $sourceIp);
    }

    /**
     * @throws CaseNotFound|TransitionNotAllowed|TransitionRefused|InvalidArgumentException
     */
    public function decline(StaffUser $user, string $requestId, string $reason, ?string $sourceIp = null): void
    {
        $this->decide($user, $requestId, false, null, $reason, $sourceIp);
    }

    private function decide(StaffUser $user, string $requestId, bool $approve, ?string $reviewOn, ?string $reason, ?string $sourceIp): ?string
    {
        try {
            return StaffContext::run($user->id, function () use ($requestId, $approve, $reviewOn, $reason, $sourceIp): ?string {
                /** @var ?string $hold */
                $hold = DB::scalar(
                    'SELECT cases.decide_hold_request(?::uuid, ?::boolean, ?::date, ?, ?::inet)',
                    [$requestId, $approve ? 'true' : 'false', $reviewOn, $reason, $sourceIp],
                );

                return $hold;
            });
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, $approve ? 'approve_hold' : 'decline_hold');
        }
    }
}
