<?php

namespace App\Actions\Sla;

use App\Domain\Sla\ShutdownNotFound;
use App\Domain\Sla\ShutdownRefused;
use App\Models\StaffUser;
use App\Support\Auth\StepUpRequired;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Ends the open shutdown (D05; issue #248; sla-escalation.md §7). The
 * clocks it paused run again from its end, which may be up to 72 hours
 * back but not before it began. The Grievance Office head or a named
 * deputy only, with a fresh step-up; sla.end_shutdown writes
 * sla.shutdown_ended.
 */
final class EndShutdown
{
    public const STEP_UP_ACTION = 'sla.shutdown_end';

    /**
     * @param  ?string  $endedAt  when it ended (ISO 8601); null for now
     *
     * @throws ShutdownRefused|ShutdownNotFound|StepUpRequired|InvalidArgumentException
     */
    public function handle(StaffUser $user, string $shutdownId, ?string $endedAt, string $reason, ?string $sourceIp = null): void
    {
        try {
            StaffContext::run($user->id, fn (): array => DB::select(
                'SELECT sla.end_shutdown(?::uuid, ?::timestamptz, ?, ?::inet)',
                [$shutdownId, $endedAt, $reason, $sourceIp],
            ));
        } catch (QueryException $e) {
            throw ShutdownErrors::map($e, self::STEP_UP_ACTION);
        }
    }
}
