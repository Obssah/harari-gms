<?php

namespace App\Actions\Audit;

use App\Domain\Audit\AuditExportTooLarge;
use App\Domain\Audit\AuditLogRefused;
use App\Support\Auth\StepUpRequired;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use Throwable;

/**
 * Turns the SQLSTATEs of audit.search_events and audit.export_events into
 * exceptions the staff site can show (issue #240; Q88).
 */
final class AuditLogErrors
{
    public static function map(QueryException $e): Throwable
    {
        $message = (string) ($e->errorInfo[2] ?? $e->getMessage());

        return match ($e->getCode()) {
            '42501' => str_contains($message, 'step-up required')
                ? new StepUpRequired(ExportAuditLog::STEP_UP_ACTION, null)
                : new AuditLogRefused('Only an auditor or the DPO reads the audit log.', previous: $e),
            '22023' => new InvalidArgumentException('The page size or the range is out of bounds.', previous: $e),
            '54000' => new AuditExportTooLarge('More than 10 000 events: narrow the export.', previous: $e),
            default => $e,
        };
    }
}
