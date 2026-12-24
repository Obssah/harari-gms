<?php

namespace App\Support\Auth;

use App\Ports\KeyManager;
use InvalidArgumentException;

/**
 * What the citizen site sends the database in place of a citizen's
 * password (ADR-0046; threat model §14; ASVS V6.2, V11.4).
 *
 * The password is stretched with Argon2id (libsodium; 64 MiB, 3 passes)
 * under the account's own random salt, and the result is keyed with
 * blind-index, with a prefix of its own so it never meets a number's
 * index or a code's hash. The database keeps only the SHA-256 of that
 * verifier, and compares and counts by itself, as it does for codes. So a
 * copy of the database holds nothing that signs anyone in, and guessing
 * passwords from it also needs the key, which is not in the database.
 *
 * Nothing here logs or keeps the password. A password is used as typed:
 * no trimming, no case change, no character rules (ASVS V6.2.5 to V6.2.9).
 */
final class PasswordVerifier
{
    /** Argon2id passes and memory in bytes: libsodium's "moderate" passes with its "interactive" memory. */
    private const PASSES = 3;

    private const MEMORY = 64 * 1024 * 1024;

    /** No password is longer in bytes: 128 characters of up to 4 bytes, so the stretch cannot be made to hash megabytes. */
    public const MAX_BYTES = 512;

    public function __construct(private readonly KeyManager $keys) {}

    /** A salt for a new password: 16 random bytes, as 32 hex digits. */
    public function newSalt(): string
    {
        return bin2hex(random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES));
    }

    /**
     * The salt to use when no account answers to $lookup: always the same
     * for the same lookup, and not guessable without the key. The work is
     * then the same as for a real account, so neither the answer nor the
     * time says whether an account exists.
     */
    public function standInSalt(string $lookup): string
    {
        return substr(hash('sha256', $this->keys->hmac('blind-index', 'password-salt:'.$lookup)), 0, 2 * SODIUM_CRYPTO_PWHASH_SALTBYTES);
    }

    /**
     * @throws InvalidArgumentException for a salt that is not 32 hex digits, or an empty or over-long password
     */
    public function derive(#[\SensitiveParameter] string $password, string $salt): string
    {
        if (preg_match('/^[0-9a-f]{32}$/', $salt) !== 1) {
            throw new InvalidArgumentException('A password salt is 32 hex digits.');
        }
        if ($password === '' || strlen($password) > self::MAX_BYTES) {
            throw new InvalidArgumentException('A password is 1 to 512 bytes.');
        }

        $stretched = sodium_crypto_pwhash(32, $password, (string) hex2bin($salt), self::PASSES, self::MEMORY, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
        try {
            return $this->keys->hmac('blind-index', 'password:'.bin2hex($stretched));
        } finally {
            sodium_memzero($stretched);
        }
    }
}
