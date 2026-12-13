<?php

namespace App\Actions\Access;

use App\Audit\AuditEvent;
use App\Audit\AuditWriter;
use App\Domain\Access\RoleChangeNotAllowed;
use App\Domain\Access\RoleChangeNotFound;
use App\Domain\Access\RoleChangeRefused;
use App\Models\StaffUser;
use App\Support\Auth\StaffSessionRegistry;
use App\Support\Auth\StepUpRequired;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use SessionHandlerInterface;

/**
 * An administrator signs another staff member out everywhere (ASVS V7.4.5;
 * issue #836; Q234): for a session thought stolen, or a computer left
 * signed in. The database moves their sessions_valid_after to now, so no
 * session of theirs outlives its next request (StaffSession::endReason),
 * and writes access.staff_sessions_ended. Then each session in the
 * registry is destroyed at once and audited as auth.session_ended with
 * reason ended_by_administrator, as EndOwnOtherSessions does for one's
 * own. Their roles, password and second factor stay as they are. Needs a
 * fresh step-up for access.staff_sessions_end.
 */
final class EndStaffSessions
{
    public const STEP_UP_ACTION = 'access.staff_sessions_end';

    public const BY_ADMINISTRATOR = 'ended_by_administrator';

    public function __construct(
        private readonly StaffSessionRegistry $registry,
        private readonly AuditWriter $audit,
    ) {}

    /**
     * @return int how many of the person's sessions were still open
     *
     * @throws RoleChangeRefused|RoleChangeNotFound|RoleChangeNotAllowed|StepUpRequired
     */
    public function handle(StaffUser $administrator, string $staffId, SessionHandlerInterface $handler, ?string $sourceIp = null): int
    {
        $this->revoke($administrator, $staffId, $sourceIp);

        $ended = $this->registry->endOthers($staffId, '', $handler);

        if ($ended > 0) {
            StaffContext::run($staffId, function () use ($staffId, $ended): void {
                foreach (range(1, $ended) as $ignored) {
                    $this->audit->record(AuditEvent::staff($staffId, 'auth.session_ended', data: ['reason' => self::BY_ADMINISTRATOR]));
                }
            });
        }

        return $ended;
    }

    /**
     * @throws RoleChangeRefused|RoleChangeNotFound|RoleChangeNotAllowed|StepUpRequired
     */
    private function revoke(StaffUser $administrator, string $staffId, ?string $sourceIp): void
    {
        try {
            StaffContext::run($administrator->id, fn () => DB::select(
                'SELECT access.end_staff_sessions(?::uuid, ?::inet)',
                [$staffId, $sourceIp],
            ));
        } catch (QueryException $e) {
            $message = (string) ($e->errorInfo[2] ?? $e->getMessage());

            throw match ($e->getCode()) {
                '42501' => match (true) {
                    str_contains($message, 'step-up required') => new StepUpRequired(self::STEP_UP_ACTION, null),
                    str_contains($message, 'own other sessions') => new RoleChangeRefused('Your own other sessions end from My sessions.', previous: $e),
                    default => new RoleChangeRefused('Only an administrator ends another person\'s sessions.', previous: $e),
                },
                'P0002', '22P02' => new RoleChangeNotFound('No such staff account.', previous: $e),
                '22023' => new RoleChangeNotAllowed('This account is disabled; its sessions have already ended.', previous: $e),
                default => $e,
            };
        }
    }
}
