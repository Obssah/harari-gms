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
 * A leaver (D12; issue #297; Q109): an administrator disables another
 * person's account with a reason. Every role in force ends now, the case
 * scopes go and the sessions end, all in one transaction. The cases the
 * person had accepted stay with them until a supervisor hands each on
 * (ListCasesWithoutOfficer, HandOverCase). Needs a fresh step-up for
 * access.staff_disable.
 */
final class DisableStaff
{
    public const STEP_UP_ACTION = 'access.staff_disable';

    /**
     * @return int the open cases the person had accepted, now without an officer who can act
     *
     * @throws RoleChangeRefused|RoleChangeNotFound|RoleChangeNotAllowed|StepUpRequired|InvalidArgumentException
     */
    public function handle(StaffUser $administrator, string $staffId, string $reason, ?string $sourceIp = null): int
    {
        try {
            return StaffContext::run($administrator->id, fn (): int => (int) DB::scalar(
                'SELECT access.disable_staff(?::uuid, ?, ?::inet)',
                [$staffId, $reason, $sourceIp],
            ));
        } catch (QueryException $e) {
            $message = (string) ($e->errorInfo[2] ?? $e->getMessage());

            throw match ($e->getCode()) {
                '42501' => match (true) {
                    str_contains($message, 'step-up required') => new StepUpRequired(self::STEP_UP_ACTION, null),
                    str_contains($message, 'own account') => new RoleChangeRefused('An administrator cannot disable their own account.', previous: $e),
                    default => new RoleChangeRefused('Only an administrator disables a staff account.', previous: $e),
                },
                'P0002', '22P02' => new RoleChangeNotFound('No such staff account.', previous: $e),
                '22023' => str_contains($message, 'already')
                    ? new RoleChangeNotAllowed('This account is already disabled.', previous: $e)
                    : new InvalidArgumentException('Disabling an account needs a reason of 10 to 2000 characters.', previous: $e),
                default => $e,
            };
        }
    }
}
