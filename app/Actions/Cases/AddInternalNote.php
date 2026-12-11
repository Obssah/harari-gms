<?php

namespace App\Actions\Cases;

use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionRefused;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A staff-only note on a case (screen C05, Notes tab; issue #190; Q63).
 * Notes are never changed: a correction is a new note. The citizen never
 * sees them. The rules are in cases.add_internal_note.
 */
final class AddInternalNote
{
    /**
     * @return string the note's id
     *
     * @throws CaseNotFound|TransitionRefused|InvalidArgumentException
     */
    public function handle(StaffUser $user, string $caseId, string $body, string $language, ?string $sourceIp = null): string
    {
        try {
            return StaffContext::run($user->id, fn (): string => (string) DB::scalar(
                'SELECT cases.add_internal_note(?::uuid, ?, ?, ?::inet)',
                [$caseId, $body, $language, $sourceIp],
            ));
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, 'add_internal_note', $caseId);
        }
    }
}
