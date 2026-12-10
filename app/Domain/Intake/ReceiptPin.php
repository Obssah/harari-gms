<?php

namespace App\Domain\Intake;

use Illuminate\Support\Facades\Hash;

/**
 * The PIN or short passphrase the citizen chooses with the receipt
 * (ADR-0017 control 3; screen A15). Stored only as an Argon2id hash with
 * its own salt. Working rules (Q43): 6 to 64 characters, not one repeated
 * character, and not a run of consecutive digits such as 123456.
 */
final class ReceiptPin
{
    public const MIN = 6;

    public const MAX = 64;

    public static function isAcceptable(#[\SensitiveParameter] string $pin): bool
    {
        $length = mb_strlen($pin);
        if ($length < self::MIN || $length > self::MAX) {
            return false;
        }

        if (count(array_unique(mb_str_split($pin))) === 1) {
            return false;
        }

        return ! (ctype_digit($pin) && (str_contains('01234567890', $pin) || str_contains('09876543210', $pin)));
    }

    /** Argon2id, with the cost set in config/hashing.php (tuned to about 250 ms in production). */
    public static function hash(#[\SensitiveParameter] string $pin): string
    {
        return Hash::driver('argon2id')->make($pin);
    }

    public static function verify(#[\SensitiveParameter] string $pin, string $hash): bool
    {
        return Hash::driver('argon2id')->check($pin, $hash);
    }
}
