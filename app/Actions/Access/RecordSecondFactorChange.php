<?php

namespace App\Actions\Access;

use App\Audit\AuditEvent;
use App\Audit\AuditWriter;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use SessionHandlerInterface;

/**
 * A staff member set up, turned off or renewed their second factor on the
 * profile page (ASVS V7.4.3, V7.5; Q212; issue #761): the change goes in
 * the audit chain, and every other session of theirs ends, as after a new
 * password (Q209). The session in use stays.
 */
final class RecordSecondFactorChange
{
    public const SET_UP = 'auth.mfa_set_up';

    public const TURNED_OFF = 'auth.mfa_turned_off';

    public const RECOVERY_CODES = 'auth.mfa_recovery_codes_renewed';

    public function __construct(
        private readonly AuditWriter $audit,
        private readonly EndOwnOtherSessions $endOthers,
    ) {}

    /**
     * @param  self::SET_UP|self::TURNED_OFF|self::RECOVERY_CODES  $change
     * @return int how many other sessions were ended
     */
    public function handle(StaffUser $user, string $change, string $currentSessionId, SessionHandlerInterface $handler): int
    {
        StaffContext::run($user->id, function () use ($user, $change): void {
            $this->audit->record(AuditEvent::staff($user->id, $change));
        });

        return $this->endOthers->handle($user, $currentSessionId, $handler, EndOwnOtherSessions::MFA_CHANGED);
    }
}
