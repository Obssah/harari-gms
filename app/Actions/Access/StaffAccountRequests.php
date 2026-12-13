<?php

namespace App\Actions\Access;

use App\Domain\Access\RoleChangeNotAllowed;
use App\Domain\Access\RoleChangeNotFound;
use App\Models\StaffUser;
use App\Support\Crypto\VaultCipher;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * New staff accounts (ASVS V6.4.1; ADR-0023, ADR-0033; Q224; issue #793).
 * One administrator asks for an account; a second, never the one who
 * asked, approves or rejects it. Approving makes the account with no
 * password and a one-use invitation valid 24 hours. Only the token's
 * SHA-256 is kept in clear; the token and the address are sealed with
 * contact-kek for the sender, so no administrator ever sees the link, and
 * no administrator ever sets a password.
 */
final class StaffAccountRequests
{
    public const REQUEST_STEP_UP = 'access.account_request';

    public const APPROVE_STEP_UP = 'access.account_approve';

    public const RESEND_STEP_UP = 'access.invitation_resend';

    public function __construct(private readonly VaultCipher $vault) {}

    /** @return string the request's id */
    public function request(StaffUser $administrator, string $name, string $email, string $reason, ?string $sourceIp = null): string
    {
        try {
            return StaffContext::run($administrator->id, fn (): string => (string) DB::scalar(
                'SELECT access.request_account(?, ?, ?, ?::inet)',
                [$name, $email, $reason, $sourceIp],
            ));
        } catch (QueryException $e) {
            throw RoleChangeErrors::map($e, self::REQUEST_STEP_UP);
        }
    }

    /** @return string|null the new account's id, or null when rejected */
    public function decide(StaffUser $administrator, string $requestId, bool $approve, ?string $reason = null, ?string $sourceIp = null): ?string
    {
        try {
            $made = StaffContext::run($administrator->id, function () use ($requestId, $approve, $reason, $sourceIp): mixed {
                $invitation = $approve ? $this->invitationFor($requestId) : [null, null, null, null];

                return DB::scalar(
                    'SELECT access.decide_account_request(?::uuid, ?, ?, ?, ?, ?, ?, ?::inet)',
                    [$requestId, $approve, $reason, ...$invitation, $sourceIp],
                );
            });
        } catch (QueryException $e) {
            throw RoleChangeErrors::map($e, self::APPROVE_STEP_UP);
        }

        return $made === null ? null : (string) $made;
    }

    /**
     * A new 24-hour invitation for an approved request, to the address two
     * administrators approved, once the last one has expired or been given
     * up and while the account is active with no password (Q227). The
     * sender then e-mails it.
     *
     * @return string the new invitation's id
     *
     * @throws RoleChangeNotAllowed|RoleChangeNotFound
     */
    public function resend(StaffUser $administrator, string $requestId, ?string $sourceIp = null): string
    {
        try {
            return StaffContext::run($administrator->id, function () use ($requestId, $sourceIp): string {
                $email = DB::scalar("SELECT email FROM access.account_requests WHERE id = ?::uuid AND decision = 'approved'", [$requestId]);
                if (! is_string($email)) {
                    throw new RoleChangeNotFound('No such approved account request.');
                }

                return (string) DB::scalar(
                    'SELECT access.resend_invitation(?::uuid, ?, ?, ?, ?, ?::inet)',
                    [$requestId, ...$this->seal($email), $sourceIp],
                );
            });
        } catch (QueryException $e) {
            throw match ($e->getCode()) {
                '55000' => new RoleChangeNotAllowed('The last invitation can still be used, or the account is disabled or has its password already.', previous: $e),
                default => RoleChangeErrors::map($e, self::RESEND_STEP_UP),
            };
        }
    }

    /**
     * What became of each approved request's newest invitation, keyed by
     * request id: waiting, sent, used, expired or given_up, and when it
     * expires. Administrators only: the database refuses anyone else.
     *
     * @return array<string, array{state: string, expires_at: string}>
     */
    public function invitationStates(StaffUser $administrator): array
    {
        /** @var list<object{account_request_id: string, state: string, expires_at: string}> $rows */
        $rows = StaffContext::run($administrator->id, fn (): array => DB::select(
            "SELECT account_request_id, state, to_char(expires_at AT TIME ZONE 'Africa/Addis_Ababa', 'YYYY-MM-DD HH24:MI') AS expires_at
             FROM access.staff_invitation_states()",
        ));

        $states = [];
        foreach ($rows as $row) {
            $states[$row->account_request_id] = ['state' => $row->state, 'expires_at' => $row->expires_at];
        }

        return $states;
    }

    /**
     * Every account request, the pending ones first, then the newest, with
     * who asked and who decided by name. No token and no invitation: those
     * are sealed for the sender. Administrators only (row-level security).
     *
     * @return list<array{id: string, name: string, email: string, reason: string, requested_by: string, requested_by_name: string, requested_at: string, decision: ?string, decided_by_name: ?string, decided_at: ?string, decision_reason: ?string}>
     */
    public function list(StaffUser $administrator): array
    {
        /** @var list<object{id: string, name: string, email: string, reason: string, requested_by: string, requested_by_name: string, requested_at: string, decision: ?string, decided_by_name: ?string, decided_at: ?string, decision_reason: ?string}> $rows */
        $rows = StaffContext::run($administrator->id, fn (): array => DB::select(
            "SELECT r.id, r.name, r.email, r.reason, r.requested_by, asker.name AS requested_by_name,
                    to_char(r.requested_at AT TIME ZONE 'Africa/Addis_Ababa', 'YYYY-MM-DD HH24:MI') AS requested_at,
                    r.decision, decider.name AS decided_by_name,
                    to_char(r.decided_at AT TIME ZONE 'Africa/Addis_Ababa', 'YYYY-MM-DD HH24:MI') AS decided_at, r.decision_reason
             FROM access.account_requests r
             JOIN access.staff_users asker ON asker.id = r.requested_by
             LEFT JOIN access.staff_users decider ON decider.id = r.decided_by
             ORDER BY r.decision IS NOT NULL, r.requested_at DESC, r.id",
        ));

        return array_map(fn (object $r): array => [
            'id' => $r->id, 'name' => $r->name, 'email' => $r->email, 'reason' => $r->reason,
            'requested_by' => $r->requested_by, 'requested_by_name' => $r->requested_by_name, 'requested_at' => $r->requested_at,
            'decision' => $r->decision, 'decided_by_name' => $r->decided_by_name, 'decided_at' => $r->decided_at,
            'decision_reason' => $r->decision_reason,
        ], $rows);
    }

    /**
     * A new token's SHA-256, and the token with the request's address sealed
     * for the sender. Read as the deciding administrator (row-level security).
     *
     * @return array{string, string, string|null, string|null}
     *
     * @throws RoleChangeNotFound
     */
    private function invitationFor(string $requestId): array
    {
        $email = DB::scalar('SELECT email FROM access.account_requests WHERE id = ?::uuid AND decision IS NULL', [$requestId]);
        if (! is_string($email)) {
            throw new RoleChangeNotFound('No such pending account request.');
        }

        return $this->seal($email);
    }

    /**
     * A new token's SHA-256, and the token with $email sealed for the sender.
     *
     * @return array{string, string, string|null, string|null}
     */
    private function seal(string $email): array
    {
        $token = self::newToken();
        $sealed = $this->vault->seal(
            ['contact_enc' => $email, 'token_enc' => $token],
            VaultCipher::CONTACT_KEK,
            'access.staff_invitations',
        );

        return [hash('sha256', $token), $sealed['wrapped_dek'], $sealed['fields']['contact_enc'], $sealed['fields']['token_enc']];
    }

    /** 256 random bits, URL-safe. */
    private static function newToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }
}
