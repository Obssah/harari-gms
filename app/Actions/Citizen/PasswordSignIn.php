<?php

namespace App\Actions\Citizen;

use App\Domain\Identity\AccountSession;
use App\Support\Auth\PasswordVerifier;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Sign in to a citizen account with its phone number, or its confirmed
 * email address, and its password (ADR-0046; issue #1118; threat model
 * §14).
 *
 * The answer is the same, and takes the same work, whether no account
 * answers, the password is wrong or the account is paused after 5 wrong
 * tries: null. For an unknown number or address the password is still
 * stretched, with a stand-in salt. The database compares, counts and
 * starts the sign-in; this class never learns which of the three it was.
 *
 * Nothing here logs the number, the address or the password.
 */
final class PasswordSignIn
{
    public function __construct(
        private readonly AccountKeys $lookups,
        private readonly PasswordVerifier $passwords,
    ) {}

    /**
     * @param  string  $login  a phone number, or an email address (anything with an "@")
     * @return AccountSession|null a new sign-in, or null for anything that does not sign in
     */
    public function signIn(#[\SensitiveParameter] string $login, #[\SensitiveParameter] string $password): ?AccountSession
    {
        $kind = str_contains($login, '@') ? 'email' : 'phone';
        try {
            $lookup = $kind === 'email' ? $this->lookups->email($login) : $this->lookups->phone($login);
        } catch (InvalidArgumentException) {
            // Not a number or an address: nothing to look for, but the same work as for one.
            $lookup = null;
        }
        if ($password === '' || strlen($password) > PasswordVerifier::MAX_BYTES) {
            return null;
        }

        $salt = $lookup === null ? null : DB::scalar('SELECT citizen.password_salt(?, ?)', [$kind, $lookup]);
        $verifier = $this->passwords->derive($password, is_string($salt) ? $salt : $this->passwords->standInSalt($lookup ?? 'none'));
        if ($lookup === null) {
            return null;
        }

        $token = AccountSessions::newToken();
        /** @var list<object{account_id: string, session_id: string, expires_at: string, failed_tries: int}> $rows */
        $rows = DB::transaction(fn () => DB::select(
            'SELECT * FROM citizen.sign_in_password(?, ?, ?, ?)',
            [$kind, $lookup, $verifier, AccountSessions::hash($token)],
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
