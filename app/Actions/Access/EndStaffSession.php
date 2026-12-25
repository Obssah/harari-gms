<?php

namespace App\Actions\Access;

use App\Audit\AuditEvent;
use App\Audit\AuditWriter;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;

/**
 * Audits a staff session that the site ended: idle, past the absolute
 * limit, or revoked by a role change, a lock or a disable (ADR-0023), or
 * a demo session once demo sign-in is off (ADR-0048).
 */
final class EndStaffSession
{
    public function __construct(private readonly AuditWriter $audit) {}

    /**
     * @param  'idle'|'absolute'|'revoked'|'not_started'|'demo_off'  $reason
     */
    public function handle(StaffUser $user, string $reason): void
    {
        StaffContext::run($user->id, function () use ($user, $reason): void {
            $this->audit->record(AuditEvent::staff($user->id, 'auth.session_ended', data: ['reason' => $reason]));
        });
    }
}
