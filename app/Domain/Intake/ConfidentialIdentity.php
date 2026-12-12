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

        $this->contact = $contactChannel === null ? null : ContactAddress::normalise($contactChannel, (string) $contact);
    }
}
