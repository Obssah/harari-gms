<?php

namespace App\Actions\Cases;

use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Support\Auth\StepUpRequired;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use Throwable;

/**
 * Turns the SQLSTATEs that cases.apply_transition and the citizen.*
 * functions raise into exceptions a site can show (database/README.md,
 * "The case state machine").
 */
final class TransitionErrors
{
    public static function map(QueryException $e, string $action, ?string $caseId = null, ?string $stepUpAction = null): Throwable
    {
        $message = (string) ($e->errorInfo[2] ?? $e->getMessage());

        return match ($e->getCode()) {
            'P0002' => new CaseNotFound('No such case.', previous: $e),
            '55000' => new TransitionNotAllowed("{$action} is not allowed now.", previous: $e),
            '22023' => new InvalidArgumentException("{$action} is missing a value it needs.", previous: $e),
            '42501' => $stepUpAction !== null && str_contains($message, 'step-up required')
                ? new StepUpRequired($stepUpAction, $caseId)
                : new TransitionRefused("{$action} is not allowed on this case.", previous: $e),
            '23514', '23505' => new TransitionRefused("{$action} is not allowed on this case.", previous: $e),
            default => $e,
        };
    }
}
