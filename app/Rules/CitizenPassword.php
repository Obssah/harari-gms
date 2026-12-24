<?php

namespace App\Rules;

use SensitiveParameter;

/**
 * The rules for a citizen account's password (ADR-0046; ASVS V6.2.1 to
 * V6.2.12), the same as for staff: 8 to 128 characters, any characters,
 * no composition rules, and not in the local list of breached passwords.
 * Nothing leaves the server.
 */
final class CitizenPassword
{
    public const MIN = 8;

    public const MAX = 128;

    /** What is wrong with the password: 'length', 'breached', or null for nothing. */
    public static function problem(#[SensitiveParameter] string $password): ?string
    {
        $length = mb_strlen($password);

        return match (true) {
            $length < self::MIN || $length > self::MAX => 'length',
            NotBreachedPassword::listed($password) => 'breached',
            default => null,
        };
    }
}
