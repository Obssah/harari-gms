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
