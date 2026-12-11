<?php

namespace App\Actions\Sla;

use App\Domain\Sla\ShutdownAlreadyDeclared;
use App\Domain\Sla\ShutdownNotFound;
use App\Domain\Sla\ShutdownRefused;
use App\Support\Auth\StepUpRequired;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use Throwable;

/**
 * Turns what sla.declare_shutdown and sla.end_shutdown raise into
 * exceptions the D05 page can show (issue #248).
 */
final class ShutdownErrors
{
    public static function map(QueryException $e, string $stepUpAction): Throwable
    {
        $message = (string) ($e->errorInfo[2] ?? $e->getMessage());

        return match ($e->getCode()) {
            '42501' => str_contains($message, 'step-up required')
                ? new StepUpRequired($stepUpAction, null)
                : new ShutdownRefused('Only the Grievance Office head or a named deputy declares or ends a shutdown.', previous: $e),
            'P0002' => new ShutdownNotFound('No open shutdown has that id.', previous: $e),
            '23505' => new ShutdownAlreadyDeclared('A shutdown is still open; end it first.', previous: $e),
            '23514', '23502', '22007', '22008', '22P02' => new InvalidArgumentException(
                'A shutdown needs a kind, a reason of 10 to 2000 characters, and a time no later than now and at most 72 hours back.',
                previous: $e,
            ),
            default => $e,
        };
    }
}
