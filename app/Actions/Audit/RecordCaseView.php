<?php

namespace App\Actions\Audit;

use App\Domain\Cases\CaseNotFound;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Record that a staff member opened a case's workspace (screen C05,
 * C05g; issue #394; FM-094; Q156): case.viewed in the audit log, for a
 * case the person can see.
 */
final class RecordCaseView
{
    /**
     * @throws CaseNotFound
     */
    public function handle(StaffUser $user, string $caseId, ?string $sourceIp = null): void
    {
        try {
            StaffContext::run($user->id, fn (): bool => DB::statement(
                'SELECT audit.record_case_view(?::uuid, ?::inet)',
                [$caseId, $sourceIp],
            ));
        } catch (QueryException $e) {
            if ($e->getCode() === 'P0002') {
                throw new CaseNotFound('No such case.', previous: $e);
            }
            throw $e;
        }
    }
}
