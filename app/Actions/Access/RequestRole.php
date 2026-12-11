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
 * An administrator asks for a role for someone else (D11; issue #250;
 * data-model.md §3.7; Q92). A second administrator decides it with
 * DecideRoleRequest. Needs a fresh step-up for access.role_request.
 */
final class RequestRole
{
    public const STEP_UP_ACTION = 'access.role_request';

    /**
     * @param  ?string  $scopeId  the office or unit, for those scopes
     * @param  ?string  $scopeLocale  har, om, am or en, for a locale scope
     * @return string the request's id
     *
     * @throws RoleChangeRefused|RoleChangeNotFound|RoleChangeNotAllowed|StepUpRequired|InvalidArgumentException
     */
    public function handle(StaffUser $administrator, string $staffId, string $role, string $scopeKind, ?string $scopeId, ?string $scopeLocale, string $reason, ?string $sourceIp = null): string
    {
        try {
            return StaffContext::run($administrator->id, fn (): string => (string) DB::scalar(
                'SELECT access.request_role(?::uuid, ?, ?, ?::uuid, ?, ?, ?::inet)',
                [$staffId, $role, $scopeKind, $scopeId, $scopeLocale, $reason, $sourceIp],
            ));
        } catch (QueryException $e) {
            throw RoleChangeErrors::map($e, self::STEP_UP_ACTION);
        }
    }
}
