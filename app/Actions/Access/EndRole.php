<?php

namespace App\Actions\Access;

use App\Domain\Access\RoleChangeNotFound;
use App\Domain\Access\RoleChangeRefused;
use App\Models\StaffUser;
use App\Support\Auth\StepUpRequired;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * An administrator ends a role assignment now, with a reason (D11; issue
 * #250; Q92). The person's case scopes follow at once, and their sessions
 * end (access.revoke_sessions_on_role_change). Needs a fresh step-up for
 * access.role_end.
 */
final class EndRole
{
    public const STEP_UP_ACTION = 'access.role_end';

    /**
     * @throws RoleChangeRefused|RoleChangeNotFound|StepUpRequired|InvalidArgumentException
     */
    public function handle(StaffUser $administrator, string $assignmentId, string $reason, ?string $sourceIp = null): void
    {
        try {
            StaffContext::run($administrator->id, fn (): array => DB::select(
                'SELECT access.end_role(?::uuid, ?, ?::inet)',
                [$assignmentId, $reason, $sourceIp],
            ));
        } catch (QueryException $e) {
            throw RoleChangeErrors::map($e, self::STEP_UP_ACTION);
        }
    }
}
