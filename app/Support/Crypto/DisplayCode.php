<?php

namespace App\Support\Crypto;

use InvalidArgumentException;

/**
 * The one-time enrolment code of a citizen display (C14; ADR-0030,
 * proposed; issue #623): 12 characters of Crockford's base 32, 60 random
 * bits, shown as XXXX-XXXX-XXXX to the administrator who registered the
 * display and typed once on the display, within 10 minutes. Only its
 * SHA-256 is kept. Typing is forgiving: case, spaces and hyphens do not
 * matter, and O, I and L are read as 0, 1 and 1.
 */
final class DisplayCode
{
    private const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    private const LENGTH = 12;

    public static function make(): string
    {
        $code = '';
        foreach (str_split(random_bytes(self::LENGTH)) as $byte) {
            // 256 is a multiple of 32, so every character is equally likely.
            $code .= self::ALPHABET[ord($byte) & 31];
        }

        return implode('-', str_split($code, 4));
    }

    /** The code as it is hashed, or null when $typed cannot be a code. */
    public static function normalise(string $typed): ?string
    {
        $code = strtr(strtoupper((string) preg_replace('/[\s-]+/', '', $typed)), ['O' => '0', 'I' => '1', 'L' => '1']);

        return strlen($code) === self::LENGTH && strspn($code, self::ALPHABET) === self::LENGTH ? $code : null;
    }

    /** The SHA-256 of the code, 32 raw bytes, as the database keeps it. */
    public static function hash(#[\SensitiveParameter] string $typed): string
    {
        $code = self::normalise($typed);
        if ($code === null) {
            throw new InvalidArgumentException('An enrolment code has 12 letters and digits.');
        }

        return hash('sha256', $code, true);
    }
}
