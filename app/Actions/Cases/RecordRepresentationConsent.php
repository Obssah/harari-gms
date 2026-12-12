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
 * Record that the represented person consented to a representative's
 * filing (screen A06, C05; issue #392; domain-model.md §4.1; Q155): how
 * (in person, by phone, by letter), once, by the staff who handle the
 * case. The rules are in cases.record_representation_consent.
 */
final class RecordRepresentationConsent
{
    public const HOWS = ['in_person', 'phone', 'letter'];

    /**
     * @throws CaseNotFound|TransitionNotAllowed|TransitionRefused|InvalidArgumentException
     */
    public function handle(StaffUser $user, string $caseId, string $how, ?string $sourceIp = null): void
    {
        try {
            StaffContext::run($user->id, fn (): bool => DB::statement(
                'SELECT cases.record_representation_consent(?::uuid, ?, ?::inet)',
                [$caseId, $how, $sourceIp],
            ));
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, 'record_representation_consent', $caseId);
        }
    }
}
