<?php

namespace App\Actions\Citizen;

use App\Domain\Identity\AccountSession;
use App\Support\Auth\PasswordVerifier;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Sign in to a citizen account with its Ethiopian mobile number and its
 * password (ADR-0046; issue #1118; threat model §14). The number is the
 * only name a citizen signs in with: an email address is for a forgotten
 * password only (ADR-0050; issue #1254).
 *
 * The answer is the same, and takes the same work, whether no account
 * answers, the password is wrong or the account is paused after 5 wrong
 * tries: null. For an unknown number or address the password is still
 * stretched, with a stand-in salt. The database compares, counts and
 * starts the sign-in; this class never learns which of the three it was.
 *
 * Nothing here logs the number or the password.
 */
final class PasswordSignIn
{
    public function __construct(
        private readonly AccountKeys $lookups,
        private readonly PasswordVerifier $passwords,
    ) {}

    /**
     * @param  string  $phone  the account's mobile number, as typed (09…, 9…, +2519…)
     * @return AccountSession|null a new sign-in, or null for anything that does not sign in
     */
    public function signIn(#[\SensitiveParameter] string $phone, #[\SensitiveParameter] string $password): ?AccountSession
    {
        try {
            $lookup = $this->lookups->phone($phone);
        } catch (InvalidArgumentException) {
            // Not an Ethiopian mobile number (an email address too): nothing to look for, but the same work as for one.
            $lookup = null;
        }
        if ($password === '' || strlen($password) > PasswordVerifier::MAX_BYTES) {
            return null;
        }

        $salt = $lookup === null ? null : DB::scalar('SELECT citizen.password_salt(?, ?)', ['phone', $lookup]);
        $verifier = $this->passwords->derive($password, is_string($salt) ? $salt : $this->passwords->standInSalt($lookup ?? 'none'));
        if ($lookup === null) {
            return null;
        }

        $token = AccountSessions::newToken();
        /** @var list<object{account_id: string, session_id: string, expires_at: string, failed_tries: int}> $rows */
        $rows = DB::transaction(fn () => DB::select(
            'SELECT * FROM citizen.sign_in_password(?, ?, ?, ?)',
            ['phone', $lookup, $verifier, AccountSessions::hash($token)],
        ));

        return $rows === [] ? null : new AccountSession(
            $rows[0]->account_id,
            $rows[0]->session_id,
            $token,
            new DateTimeImmutable($rows[0]->expires_at),
            $rows[0]->failed_tries,
        );
    }
}
