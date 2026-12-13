<?php

namespace App\Actions\Access;

use App\Domain\Access\RoleChangeNotAllowed;
use App\Domain\Access\RoleChangeNotFound;
use App\Domain\Access\RoleChangeRefused;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * A staff member who lost their authenticator app (ASVS V6.4.4, V6.4.6;
 * ADR-0034; Q229; issue #803). One administrator asks to reset another
 * account; a second, never the one who asked and never the person,
 * approves or rejects it. Approving clears the password, the authenticator
 * and the recovery codes, ends the sessions and makes a one-use invitation
 * valid 24 hours to the account's own address, sealed for the sender as for
 * a new account (StaffAccountRequests::seal). No administrator sees the
 * link or sets a password.
 */
final class StaffFactorResets
{
    public const REQUEST_STEP_UP = 'access.factor_reset_request';

    public const APPROVE_STEP_UP = 'access.factor_reset_approve';

    public const RESEND_STEP_UP = 'access.reset_invitation_resend';

    public function __construct(private readonly StaffAccountRequests $requests) {}

    /** @return string the reset's id */
    public function request(StaffUser $administrator, string $staffId, string $reason, ?string $sourceIp = null): string
    {
        try {
            return StaffContext::run($administrator->id, fn (): string => (string) DB::scalar(
                'SELECT access.request_factor_reset(?::uuid, ?, ?::inet)',
                [$staffId, $reason, $sourceIp],
            ));
        } catch (QueryException $e) {
            throw self::refusal($e, self::REQUEST_STEP_UP);
        }
    }

    /** @return string|null the new invitation's id, or null when rejected */
    public function decide(StaffUser $administrator, string $resetId, bool $approve, ?string $reason = null, ?string $sourceIp = null): ?string
    {
        try {
            $invited = StaffContext::run($administrator->id, function () use ($resetId, $approve, $reason, $sourceIp): mixed {
                $invitation = $approve ? $this->invitationFor($resetId) : [null, null, null, null];

                return DB::scalar(
                    'SELECT access.decide_factor_reset(?::uuid, ?, ?, ?, ?, ?, ?, ?::inet)',
                    [$resetId, $approve, $reason, ...$invitation, $sourceIp],
                );
            });
        } catch (QueryException $e) {
            throw self::refusal($e, self::APPROVE_STEP_UP);
        }

        return $invited === null ? null : (string) $invited;
    }

    /**
     * A fresh link valid 24 hours for an approved reset, to the account's
     * own address, once the last can no longer be used: expired or not
     * delivered (issue #807).
     *
     * @return string the new invitation's id
     */
    public function resend(StaffUser $administrator, string $resetId, ?string $sourceIp = null): string
    {
        try {
            return StaffContext::run($administrator->id, function () use ($resetId, $sourceIp): string {
                $email = DB::scalar(
                    "SELECT s.email FROM access.factor_resets f JOIN access.staff_users s ON s.id = f.staff_user_id
                     WHERE f.id = ?::uuid AND f.decision = 'approved'",
                    [$resetId],
                );
                if (! is_string($email)) {
                    throw new RoleChangeNotFound('No such approved reset.');
                }

                return (string) DB::scalar(
                    'SELECT access.resend_reset_invitation(?::uuid, ?, ?, ?, ?, ?::inet)',
                    [$resetId, ...$this->requests->seal($email), $sourceIp],
                );
            });
        } catch (QueryException $e) {
            throw match ($e->getCode()) {
                '55000' => new RoleChangeNotAllowed('The last link can still be used, or the account is disabled or has its password already.', previous: $e),
                default => RoleChangeErrors::map($e, self::RESEND_STEP_UP),
            };
        }
    }

    /**
     * What became of each approved reset's newest invitation, keyed by
     * reset id: waiting, sent, used, expired or given_up, and when it
     * expires. Administrators only: the database refuses anyone else.
     *
     * @return array<string, array{state: string, expires_at: string}>
     */
    public function invitationStates(StaffUser $administrator): array
    {
        /** @var list<object{factor_reset_id: string, state: string, expires_at: string}> $rows */
        $rows = StaffContext::run($administrator->id, fn (): array => DB::select(
            "SELECT factor_reset_id, state, to_char(expires_at AT TIME ZONE 'Africa/Addis_Ababa', 'YYYY-MM-DD HH24:MI') AS expires_at
             FROM access.factor_reset_invitation_states()",
        ));

        $states = [];
        foreach ($rows as $row) {
            $states[$row->factor_reset_id] = ['state' => $row->state, 'expires_at' => $row->expires_at];
        }

        return $states;
    }

    /**
     * Every reset, the pending ones first, then the newest, with the person,
     * who asked and who decided by name. Administrators only (row-level
     * security).
     *
     * @return list<array{id: string, staff_user_id: string, staff_name: string, staff_email: string, reason: string, requested_by: string, requested_by_name: string, requested_at: string, decision: ?string, decided_by_name: ?string, decided_at: ?string, decision_reason: ?string}>
     */
    public function list(StaffUser $administrator): array
    {
        /** @var list<object{id: string, staff_user_id: string, staff_name: string, staff_email: string, reason: string, requested_by: string, requested_by_name: string, requested_at: string, decision: ?string, decided_by_name: ?string, decided_at: ?string, decision_reason: ?string}> $rows */
        $rows = StaffContext::run($administrator->id, fn (): array => DB::select(
            "SELECT f.id, f.staff_user_id, person.name AS staff_name, person.email AS staff_email, f.reason,
                    f.requested_by, asker.name AS requested_by_name,
                    to_char(f.requested_at AT TIME ZONE 'Africa/Addis_Ababa', 'YYYY-MM-DD HH24:MI') AS requested_at,
                    f.decision, decider.name AS decided_by_name,
                    to_char(f.decided_at AT TIME ZONE 'Africa/Addis_Ababa', 'YYYY-MM-DD HH24:MI') AS decided_at, f.decision_reason
             FROM access.factor_resets f
             JOIN access.staff_users person ON person.id = f.staff_user_id
             JOIN access.staff_users asker ON asker.id = f.requested_by
             LEFT JOIN access.staff_users decider ON decider.id = f.decided_by
             ORDER BY f.decision IS NOT NULL, f.requested_at DESC, f.id",
        ));

        return array_map(fn (object $r): array => [
            'id' => $r->id, 'staff_user_id' => $r->staff_user_id, 'staff_name' => $r->staff_name, 'staff_email' => $r->staff_email,
            'reason' => $r->reason, 'requested_by' => $r->requested_by, 'requested_by_name' => $r->requested_by_name,
            'requested_at' => $r->requested_at, 'decision' => $r->decision, 'decided_by_name' => $r->decided_by_name,
            'decided_at' => $r->decided_at, 'decision_reason' => $r->decision_reason,
        ], $rows);
    }

    /**
     * The active accounts with a password that $administrator may ask to
     * reset (never their own), by name.
     *
     * @return array<string, string> id => "name (email)"
     */
    public function resettable(StaffUser $administrator): array
    {
        /** @var list<object{id: string, name: string, email: string}> $rows */
        $rows = StaffContext::run($administrator->id, fn (): array => DB::select(
            "SELECT s.id, s.name, s.email FROM access.staff_users s
             WHERE s.status = 'active' AND s.password_hash IS NOT NULL AND s.id <> access.current_staff_id()
             ORDER BY s.name, s.email",
        ));

        $accounts = [];
        foreach ($rows as $row) {
            $accounts[$row->id] = $row->name.' ('.$row->email.')';
        }

        return $accounts;
    }

    /**
     * A new token's SHA-256, and the token with the account's own address
     * sealed for the sender.
     *
     * @return array{string, string, string|null, string|null}
     */
    private function invitationFor(string $resetId): array
    {
        $email = DB::scalar(
            'SELECT s.email FROM access.factor_resets f JOIN access.staff_users s ON s.id = f.staff_user_id
             WHERE f.id = ?::uuid AND f.decision IS NULL',
            [$resetId],
        );

        if (! is_string($email)) {
            throw new RoleChangeNotFound('No such pending reset.');
        }

        return $this->requests->seal($email);
    }

    private static function refusal(QueryException $e, string $stepUp): Throwable
    {
        $message = (string) ($e->errorInfo[2] ?? $e->getMessage());

        return match ($e->getCode()) {
            '42501' => str_contains($message, 'own account')
                ? new RoleChangeRefused('An administrator cannot reset their own account.', previous: $e)
                : (str_contains($message, 'step-up required')
                    ? RoleChangeErrors::map($e, $stepUp)
                    : new RoleChangeRefused('Only another administrator, not the person, may do this.', previous: $e)),
            'P0002', '22P02' => new RoleChangeNotFound('No such pending reset or staff account.', previous: $e),
            '55000', '23505' => new RoleChangeNotAllowed('The account is disabled, has no password yet, or a reset of it is waiting already.', previous: $e),
            '22023', '23514' => new InvalidArgumentException('A reset needs a reason of 10 to 2000 characters.', previous: $e),
            default => $e,
        };
    }
}
