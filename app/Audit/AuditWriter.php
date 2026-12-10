<?php

namespace App\Audit;

use Illuminate\Support\Facades\DB;
use LogicException;
use stdClass;

/**
 * The one audit writer (architecture.md §4.1 rule 3; data-model.md §8).
 *
 * It writes in the transaction of the change it records, so a change that
 * rolls back takes its event with it; outside a transaction it refuses.
 * It takes the gms_audit role for the one statement, then returns to the
 * caller's role. Its own savepoint undoes the role switch if the insert
 * fails. The database sets the id, the time and the hashes.
 */
final class AuditWriter
{
    private const ROLE_PATTERN = '/^[a-z_][a-z0-9_]*$/';

    public function record(AuditEvent $event): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException(
                'An audit event is written in the transaction of the change it records (data-model.md §8).'
            );
        }

        DB::transaction(function () use ($event): void {
            $role = (string) DB::scalar('SELECT current_user');
            if (preg_match(self::ROLE_PATTERN, $role) !== 1) {
                throw new LogicException('Unexpected database role name.');
            }

            DB::statement('SET LOCAL ROLE gms_audit');
            DB::statement('SELECT audit.append(?, ?::uuid, ?, ?, ?::uuid, ?, ?::jsonb, ?::inet)', [
                $event->actorKind->value,
                $event->actorRef,
                $event->actorRole,
                $event->action,
                $event->caseId,
                $event->subject,
                json_encode(
                    $event->data === [] ? new stdClass : $event->data,
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
                ),
                $event->sourceIp,
            ]);
            DB::statement('SET LOCAL ROLE "'.$role.'"');
        });
    }
}
