<?php

namespace App\Actions\Citizen;

use App\Domain\Cases\CaseNotFound;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The filer's view of one case, holding its proof (screen A17; issue #112):
 * the public stage and its note, never the internal state, internal notes
 * or staff names. citizen.case_view decides what is shown; a merged case
 * shows its primary case's stage (domain-model.md §1.4, §1.5).
 */
final class ViewCase
{
    /**
     * @return array{reference: string, public_stage: string, public_note: ?string, closure_reason: ?string, stage_since: string}
     *
     * @throws CaseNotFound for an unknown case or a proof that does not open it, alike
     */
    public function handle(string $caseId, string $proof): array
    {
        try {
            // In its own transaction, as the other case actions: a refused
            // proof then leaves any outer transaction usable.
            $row = DB::transaction(fn () => $this->select($caseId, $proof));
        } catch (QueryException $e) {
            if ($e->getCode() === 'P0002') {
                throw new CaseNotFound('No such case.', previous: $e);
            }

            throw $e;
        }

        if ($row === null) {
            throw new CaseNotFound('No such case.');
        }

        return [
            'reference' => $row->reference,
            'public_stage' => $row->public_stage,
            'public_note' => $row->public_note,
            'closure_reason' => $row->closure_reason,
            'stage_since' => $row->stage_since,
        ];
    }

    /**
     * @return object{reference: string, public_stage: string, public_note: ?string, closure_reason: ?string, stage_since: string}|null
     */
    private function select(string $caseId, string $proof): ?object
    {
        return DB::selectOne(
            'SELECT reference, public_stage, public_note, closure_reason, stage_since FROM citizen.case_view(?::uuid, ?)',
            [$caseId, $proof],
        );
    }
}
