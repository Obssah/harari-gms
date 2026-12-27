<?php

namespace App\Domain\Intake;

use InvalidArgumentException;

/**
 * A citizen's phone or email address, checked and normalised the same way
 * wherever one is given: a contact sealed with a confidential filing
 * (issue #74) and the address for the opt-in receipt copy (issue #362).
 */
final class ContactAddress
{
    public const CHANNELS = ['sms', 'email'];

    /**
     * The phone field's `pattern` (ADR-0050; issue #1254): the numbers
     * isMobile() takes, so the browser stops a wrong one before it is
     * sent, with no script. A browser anchors it at both ends. Every
     * bracket and dash is escaped, as the `v` flag that browsers compile
     * it with requires.
     */
    public const MOBILE_PATTERN = self::GAP.'(\+?'.self::GAP.'2'.self::GAP.'5'.self::GAP.'1'.self::GAP.'|0'.self::GAP.')?[79]('.self::GAP.'[0-9]){8}'.self::GAP;

    /** What people put between digits: spaces, dashes and brackets, as phone() drops them. */
    private const GAP = '[\s\-\(\)]*';

    /**
     * @throws InvalidArgumentException for an unknown channel or an address that is not one
     */
    public static function normalise(string $channel, #[\SensitiveParameter] string $contact): string
    {
        return match ($channel) {
            'sms' => self::phone($contact),
            'email' => self::email($contact),
            default => throw new InvalidArgumentException('A contact is by sms or email.'),
        };
    }

    /**
     * Whether the text is an Ethiopian mobile number, in any of the ways
     * people write one: 0911…, 911…, 251911…, +251911…, with spaces,
     * dashes or brackets. The citizen signs in with it (ADR-0050; issue
     * #1254), and the phone field's pattern accepts the same numbers.
     */
    public static function isMobile(#[\SensitiveParameter] string $phone): bool
    {
        try {
            self::phone($phone);
        } catch (InvalidArgumentException) {
            return false;
        }

        return true;
    }

    /**
     * An Ethiopian mobile number, as +2519… or +2517… (E.164).
     */
    private static function phone(#[\SensitiveParameter] string $phone): string
    {
        $digits = (string) preg_replace('/[\s\-()]/', '', $phone);
        $digits = (string) preg_replace('/^(?:\+?251|0)/', '', $digits);

        if (preg_match('/^[79]\d{8}$/', $digits) !== 1) {
            throw new InvalidArgumentException('Not an Ethiopian mobile number.');
        }

        return '+251'.$digits;
    }

    private static function email(#[\SensitiveParameter] string $email): string
    {
        $email = trim($email);

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || mb_strlen($email) > 254) {
            throw new InvalidArgumentException('Not an email address.');
        }

        return $email;
    }
}
