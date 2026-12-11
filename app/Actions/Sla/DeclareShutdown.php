<?php

namespace App\Actions\Sla;

use App\Domain\Sla\ShutdownAlreadyDeclared;
use App\Domain\Sla\ShutdownRefused;
use App\Models\StaffUser;
use App\Support\Auth\StepUpRequired;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Declares a region-wide internet or SMS shutdown (D05; issue #248;
 * sla-escalation.md §7; Q25). Every running clock pauses from its start,
 * which may be up to 72 hours back. The Grievance Office head or a named
 * deputy only, with a fresh step-up; the rules are in
 * sla.declare_shutdown, which writes sla.shutdown_declared.
 */
final class DeclareShutdown
{
    public const STEP_UP_ACTION = 'sla.shutdown_declare';

    public const KINDS = ['internet', 'sms', 'both'];

    /**
     * @param  ?string  $startedAt  when it began (ISO 8601); null for now
     * @param  ?string  $publicNoteKey  the note citizens see; sla.shutdown.<kind> when null
     * @return string the declaration's id
     *
     * @throws ShutdownRefused|ShutdownAlreadyDeclared|StepUpRequired|InvalidArgumentException
     */
    public function handle(StaffUser $user, string $kind, ?string $startedAt, string $reason, ?string $publicNoteKey = null, ?string $sourceIp = null): string
    {
        if (! in_array($kind, self::KINDS, true)) {
            throw new InvalidArgumentException('A shutdown is one of: '.implode(', ', self::KINDS).'.');
        }

        try {
            return StaffContext::run($user->id, fn (): string => (string) DB::scalar(
                'SELECT sla.declare_shutdown(?, ?::timestamptz, ?, ?, ?::inet)',
                [$kind, $startedAt, $reason, $publicNoteKey ?? "sla.shutdown.{$kind}", $sourceIp],
            ));
        } catch (QueryException $e) {
            throw ShutdownErrors::map($e, self::STEP_UP_ACTION);
        }
    }
}
