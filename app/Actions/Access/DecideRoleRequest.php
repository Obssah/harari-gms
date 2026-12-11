<?php

namespace App\Actions\Access;

use App\Domain\Access\RoleChangeNotAllowed;
use App\Domain\Access\RoleChangeNotFound;
use App\Domain\Access\RoleChangeRefused;
use App\Models\StaffUser;
use App\Support\Auth\StepUpRequired;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A second administrator approves or rejects a role request (D11; issue
 * #250; Q92): never the requester or the person it is for. Approving
 * makes the role assignment, in force at once, and the person's case
 * scopes follow it. Rejecting needs a reason. Needs a fresh step-up for
 * access.role_approve either way.
 */
final class DecideRoleRequest
{
    public const STEP_UP_ACTION = 'access.role_approve';

    /**
     * @return ?string the new assignment's id; null when rejected
     *
     * @throws RoleChangeRefused|RoleChangeNotFound|RoleChangeNotAllowed|StepUpRequired|InvalidArgumentException
     */
    public function handle(StaffUser $administrator, string $requestId, bool $approve, ?string $reason = null, ?string $sourceIp = null): ?string
    {
        try {
            $made = StaffContext::run($administrator->id, fn (): mixed => DB::scalar(
                'SELECT access.decide_role_request(?::uuid, ?, ?, ?::inet)',
                [$requestId, $approve, $reason, $sourceIp],
            ));
        } catch (QueryException $e) {
            throw RoleChangeErrors::map($e, self::STEP_UP_ACTION);
        }

        return is_string($made) ? $made : null;
    }
}
