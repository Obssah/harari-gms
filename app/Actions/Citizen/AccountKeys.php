<?php

namespace App\Actions\Citizen;

use App\Domain\Intake\ContactAddress;
use App\Ports\KeyManager;
use InvalidArgumentException;

/**
 * The blind indexes a citizen account is found by (ADR-0046; issue
 * #1118): the phone number's, as PhoneSignIn makes it, and the email
 * address's. An address is matched without regard to case. Each has its
 * own prefix under blind-index, so the two never meet.
 */
final class AccountKeys
{
    public function __construct(private readonly KeyManager $keys) {}

    /**
     * @throws InvalidArgumentException for a number that is not an Ethiopian mobile
     */
    public function phone(#[\SensitiveParameter] string $phone): string
    {
        return $this->keys->hmac('blind-index', 'phone:'.ContactAddress::normalise('sms', $phone));
    }

    /**
     * @throws InvalidArgumentException for text that is not an email address
     */
    public function email(#[\SensitiveParameter] string $email): string
    {
        return $this->keys->hmac('blind-index', 'email:'.mb_strtolower(ContactAddress::normalise('email', $email)));
    }
}
