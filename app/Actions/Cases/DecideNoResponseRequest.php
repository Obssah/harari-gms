<?php

namespace App\Actions\Cases;

use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A supervisor or the queue handler decides an officer's request to close
 * a case for no response (staff-console-map.md T20; issue #366; Q143),
 * never the person who asked. Approving takes T20; declining needs a
 * reason the citizen never sees. The rules are in
 * cases.decide_no_response_request.
 */
final class DecideNoResponseRequest
{
    /**
     * @throws CaseNotFound|TransitionNotAllowed|TransitionRefused|InvalidArgumentException
     */
    public function approve(StaffUser $user, string $requestId, ?string $sourceIp = null): void
    {
        $this->decide($user, $requestId, true, null, $sourceIp);
    }

    /**
     * @throws CaseNotFound|TransitionNotAllowed|TransitionRefused|InvalidArgumentException
     */
    public function decline(StaffUser $user, string $requestId, string $reason, ?string $sourceIp = null): void
    {
        $this->decide($user, $requestId, false, $reason, $sourceIp);
    }

    private function decide(StaffUser $user, string $requestId, bool $approve, ?string $reason, ?string $sourceIp): void
    {
        try {
            StaffContext::run($user->id, fn () => DB::scalar(
                'SELECT cases.decide_no_response_request(?::uuid, ?::boolean, ?, ?::inet)',
                [$requestId, $approve ? 'true' : 'false', $reason, $sourceIp],
            ));
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, $approve ? 'approve_no_response' : 'decline_no_response');
        }
    }
}
