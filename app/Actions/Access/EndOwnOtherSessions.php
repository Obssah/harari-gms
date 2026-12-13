<?php

namespace App\Actions\Access;

use App\Audit\AuditEvent;
use App\Audit\AuditWriter;
use App\Models\StaffUser;
use App\Support\Auth\StaffSessionRegistry;
use App\Support\Database\StaffContext;
use SessionHandlerInterface;

/**
 * Ends all of a staff member's sessions but the one they are using (ADR-0023;
 * ASVS V7.4.3; Q209; issue #753): from "My sessions", or by itself after they
 * change their password or their second factor (issue #761). Each session
 * ended is audited as auth.session_ended with the reason.
 */
final class EndOwnOtherSessions
{
    public const BY_OWNER = 'ended_by_owner';

    public const PASSWORD_CHANGED = 'password_changed';

    public const MFA_CHANGED = 'mfa_changed';

    public function __construct(
        private readonly StaffSessionRegistry $registry,
        private readonly AuditWriter $audit,
    ) {}

    /**
     * @param  self::BY_OWNER|self::PASSWORD_CHANGED|self::MFA_CHANGED  $reason
     * @return int how many sessions were ended
     */
    public function handle(StaffUser $user, string $currentSessionId, SessionHandlerInterface $handler, string $reason): int
    {
        $ended = $this->registry->endOthers($user->id, $currentSessionId, $handler);

        if ($ended > 0) {
            StaffContext::run($user->id, function () use ($user, $ended, $reason): void {
                foreach (range(1, $ended) as $ignored) {
                    $this->audit->record(AuditEvent::staff($user->id, 'auth.session_ended', data: ['reason' => $reason]));
                }
            });
        }

        return $ended;
    }
}
