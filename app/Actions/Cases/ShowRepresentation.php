<?php

namespace App\Actions\Cases;

use App\Domain\Cases\CaseNotFound;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * For a case filed by a representative (screen C05; issue #392; Q155),
 * whether the represented person's consent is recorded, when and how.
 * Null for a case not filed by a representative. The represented
 * person's name stays in the vault.
 */
final class ShowRepresentation
{
    /**
     * @return array{consent_recorded_at: ?string, consent_how: ?string}|null
     *
     * @throws CaseNotFound
     */
    public function handle(StaffUser $user, string $caseId): ?array
    {
        try {
            /** @var object{consent_recorded_at: ?string, consent_how: ?string}|null $row */
            $row = StaffContext::run($user->id, fn (): ?object => DB::selectOne(
                'SELECT consent_recorded_at, consent_how FROM cases.case_representation(?::uuid)',
                [$caseId],
            ));
        } catch (QueryException $e) {
            if ($e->getCode() === 'P0002') {
                throw new CaseNotFound('No such case.');
            }
            throw $e;
        }

        return $row === null ? null : [
            'consent_recorded_at' => $row->consent_recorded_at,
            'consent_how' => $row->consent_how,
        ];
    }
}
