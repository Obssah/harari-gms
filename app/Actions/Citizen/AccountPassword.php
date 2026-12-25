<?php

namespace App\Actions\Citizen;

use App\Domain\Identity\InvalidAccountField;
use App\Domain\Identity\NotSignedIn;
use App\Rules\CitizenPassword;
use App\Support\Auth\PasswordVerifier;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The password of the signed-in citizen's account (ADR-0046; issue #1139;
 * threat model §20): whether it has one, and changing it.
 *
 * - change() needs the current password. The database compares it as it
 *   does at sign-in: a wrong one counts, and every 5th pauses the account
 *   for 15 minutes.
 * - An account made with an SMS code has no password; it sets its first
 *   one, and nothing is asked.
 * - A changed password ends every sign-in of the account, this one too,
 *   and a notice goes to its confirmed email address.
 *
 * Nothing here logs a password.
 */
final class AccountPassword
{
    public const CHANGED = 'changed';

    public const WRONG = 'wrong';

    public const PAUSED = 'paused';

    public const ENDED = 'ended';

    public function __construct(private readonly PasswordVerifier $passwords) {}

    /**
     * @return bool whether the signed-in account has a password
     *
     * @throws NotSignedIn with no live sign-in
     */
    public function has(#[\SensitiveParameter] ?string $token): bool
    {
        return $this->salt(AccountSessions::hash($token) ?? throw new NotSignedIn) !== null;
    }

    /**
     * What the database compares for the current password: the verifier
     * of what was typed.
     *
     * @return array{asked: bool, verifier: string|null} asked is false for an account with no password; the verifier is null when nothing usable was typed
     *
     * @throws NotSignedIn with no live sign-in
     */
    public function current(string $sessionHash, #[\SensitiveParameter] ?string $typed): array
    {
        $salt = $this->salt($sessionHash);
        if ($salt === null) {
            return ['asked' => false, 'verifier' => null];
        }
        if ($typed === null || $typed === '' || strlen($typed) > PasswordVerifier::MAX_BYTES) {
            return ['asked' => true, 'verifier' => null];
        }

        return ['asked' => true, 'verifier' => $this->passwords->derive($typed, $salt)];
    }

    /**
     * @return string CHANGED (every sign-in of the account has ended), WRONG (the try counts, unless nothing was typed), PAUSED or ENDED (no live sign-in)
     *
     * @throws InvalidAccountField for a new password that cannot be used (nothing is tried)
     * @throws InvalidArgumentException for an unknown language
     */
    public function change(
        #[\SensitiveParameter] ?string $token,
        #[\SensitiveParameter] ?string $current,
        #[\SensitiveParameter] string $new,
        string $locale,
    ): string {
        if (! in_array($locale, PhoneSignIn::LOCALES, true)) {
            throw new InvalidArgumentException('Not a language of the site.');
        }
        if (CitizenPassword::problem($new) !== null) {
            throw new InvalidAccountField('password');
        }
        $hash = AccountSessions::hash($token);
        if ($hash === null) {
            return self::ENDED;
        }

        try {
            $typed = $this->current($hash, $current);
        } catch (NotSignedIn) {
            return self::ENDED;
        }
        if ($typed['asked'] && ! is_string($typed['verifier'])) {
            return self::WRONG;
        }
        $salt = $this->passwords->newSalt();

        return (string) DB::transaction(fn () => DB::scalar(
            'SELECT citizen.change_password(?, ?, ?, ?, ?)',
            [$hash, $typed['verifier'], $salt, $this->passwords->derive($new, $salt), $locale],
        ));
    }

    /**
     * @return string|null the salt of the account's password; null for an account with none
     *
     * @throws NotSignedIn with no live sign-in
     */
    private function salt(string $sessionHash): ?string
    {
        // The hash and its salt are set together, so no salt means no password.
        /** @var list<object{has_password: bool, password_salt: string|null}> $rows */
        $rows = DB::transaction(fn () => DB::select('SELECT * FROM citizen.own_password(?)', [$sessionHash]));
        if ($rows === []) {
            throw new NotSignedIn;
        }

        return $rows[0]->password_salt;
    }
}
