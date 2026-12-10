<?php

namespace App\Support\Auth;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Spends a step-up grant inside a sensitive action's transaction
 * (ADR-0023; access.use_step_up). Returns the grant's id, for rows that
 * must point at it.
 */
final class StepUp
{
    /**
     * @throws StepUpRequired
     */
    public static function consume(string $action, ?string $caseId = null): string
    {
        DB::beginTransaction();

        try {
            $grantId = (string) DB::scalar('SELECT access.use_step_up(?, ?::uuid)', [$action, $caseId]);
        } catch (QueryException $e) {
            DB::rollBack();

            if ($e->getCode() === '42501') {
                throw new StepUpRequired($action, $caseId);
            }

            throw $e;
        }

        DB::commit();

        return $grantId;
    }
}
