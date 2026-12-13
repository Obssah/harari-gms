<?php

namespace App\Actions\Access;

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
