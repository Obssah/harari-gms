<?php

namespace App\Actions\Access;

use App\Audit\AuditEvent;
use App\Audit\AuditWriter;
use App\Models\StaffUser;
use App\Support\Auth\StaffSessionRegistry;
use App\Support\Database\StaffContext;
use SessionHandlerInterface;

/**
 * A staff member ends one of their own other sessions from "My sessions"
 * (ADR-0023). Only their own sessions can be found by handle, and the
 * current one is ended by signing out instead.
 */
final class EndOwnSession
{
    public function __construct(
        private readonly StaffSessionRegistry $registry,
        private readonly AuditWriter $audit,
    ) {}

    public function handle(StaffUser $user, string $handle, string $currentSessionId, SessionHandlerInterface $handler): bool
    {
        if ($handle === StaffSessionRegistry::handle($currentSessionId)) {
            return false;
        }

        if (! $this->registry->end($user->id, $handle, $handler)) {
            return false;
        }

        StaffContext::run($user->id, function () use ($user): void {
            $this->audit->record(AuditEvent::staff($user->id, 'auth.session_ended', data: ['reason' => 'ended_by_owner']));
        });

        return true;
    }
}
