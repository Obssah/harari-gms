<?php

namespace App\Actions\Citizen;

use App\Actions\Cases\TransitionErrors;
use App\Domain\Cases\CaseNotFound;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * What the filer may do with their case now (screens A17, A21, A22;
 * issue #850; Q240): withdraw, rate the decision, appeal, and until when.
 * citizen.case_choices mirrors the rules of the citizen.* actions, which
 * still decide.
 */
final class CaseChoices
{
    /**
     * @return array{can_withdraw: bool, can_rate: bool, score: ?int, can_appeal: bool, rate_until: ?string, appeal_until: ?string}
     *
     * @throws CaseNotFound for an unknown case or a proof that does not open it, alike
     */
    public function handle(string $caseId, string $proof): array
    {
        try {
            /** @var object{can_withdraw: bool, can_rate: bool, score: ?int, can_appeal: bool, rate_until: ?string, appeal_until: ?string} $row */
            $row = DB::transaction(fn (): ?object => DB::selectOne(
                'SELECT can_withdraw, can_rate, score, can_appeal, rate_until, appeal_until FROM citizen.case_choices(?::uuid, ?)',
                [$caseId, $proof],
            ));
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, 'case_choices');
        }

        return [
            'can_withdraw' => $row->can_withdraw,
            'can_rate' => $row->can_rate,
            'score' => $row->score,
            'can_appeal' => $row->can_appeal,
            'rate_until' => $row->rate_until,
            'appeal_until' => $row->appeal_until,
        ];
    }
}
