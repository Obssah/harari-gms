<?php

namespace App\Domain\Intake;

use InvalidArgumentException;

/**
 * Who a confidential filer is (domain-model.md §4.1): sealed in the vault
 * at once, never stored with the case. The contact is optional; without
 * it, the filer follows the case with the receipt only.
 */
final readonly class ConfidentialIdentity
{
    public const NAME_MAX = 200;

    public ?string $contact;

    /**
     * @param  string|null  $contactChannel  sms or email
     *
     * @throws InvalidArgumentException
     */
    public function __construct(
        #[\SensitiveParameter] public string $name,
        #[\SensitiveParameter] public ?string $representedPerson = null,
        public ?string $contactChannel = null,
        #[\SensitiveParameter] ?string $contact = null,
    ) {
        foreach ([$name, $representedPerson] as $value) {
            if ($value !== null && (trim($value) === '' || mb_strlen($value) > self::NAME_MAX || preg_match('/\p{Cc}/u', $value) === 1)) {
                throw new InvalidArgumentException('A name is 1 to 200 characters, without control characters.');
            }
        }

        if (($contactChannel === null) !== ($contact === null)) {
            throw new InvalidArgumentException('A contact needs its channel, and a channel its contact.');
        }

        $this->contact = match ($contactChannel) {
            null => null,
            'sms' => self::phone((string) $contact),
            'email' => self::email((string) $contact),
            default => throw new InvalidArgumentException('A contact is by sms or email.'),
        };
    }

    /**
     * An Ethiopian mobile number, as +2519… or +2517… (E.164).
     */
    private static function phone(string $phone): string
    {
        $digits = (string) preg_replace('/[\s\-()]/', '', $phone);
        $digits = (string) preg_replace('/^(?:\+?251|0)/', '', $digits);

        if (preg_match('/^[79]\d{8}$/', $digits) !== 1) {
            throw new InvalidArgumentException('Not an Ethiopian mobile number.');
        }

        return '+251'.$digits;
    }

    private static function email(string $email): string
    {
        $email = trim($email);

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || mb_strlen($email) > 254) {
            throw new InvalidArgumentException('Not an email address.');
        }

        return $email;
    }
}
