<?php

namespace App\Actions\Access;

use App\Domain\Access\RoleChangeNotAllowed;
use App\Domain\Access\RoleChangeNotFound;
use App\Domain\Access\RoleChangeRefused;
use App\Support\Auth\StepUpRequired;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use Throwable;

/**
 * Turns what access.request_role, access.decide_role_request and
 * access.end_role raise into exceptions the D11 page can show (issue #250).
 */
final class RoleChangeErrors
{
    public static function map(QueryException $e, string $stepUpAction): Throwable
    {
        $message = (string) ($e->errorInfo[2] ?? $e->getMessage());

        return match ($e->getCode()) {
            '42501' => str_contains($message, 'step-up required')
                ? new StepUpRequired($stepUpAction, null)
                : new RoleChangeRefused('Only another administrator may make this role change.', previous: $e),
            'P0002' => new RoleChangeNotFound('No such pending request, role in force or active staff member.', previous: $e),
            '55000', '23505' => new RoleChangeNotAllowed('The person already holds or is waiting for that role there, or is no longer active.', previous: $e),
            '22023', '23514', '23502', '22P02' => new InvalidArgumentException(
                'A role change needs a role, a scope it takes, and a reason of 10 to 2000 characters.',
                previous: $e,
            ),
            default => $e,
        };
    }
}
