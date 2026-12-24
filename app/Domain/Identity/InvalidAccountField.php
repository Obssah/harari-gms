<?php

namespace App\Domain\Identity;

use InvalidArgumentException;

/**
 * One thing typed for a citizen account cannot be used (ADR-0046; issue
 * #1118). $field is 'name', 'phone', 'email', 'password' or 'locale'; the
 * message never repeats what was typed.
 */
final class InvalidAccountField extends InvalidArgumentException
{
    public function __construct(public readonly string $field)
    {
        parent::__construct("The account's {$field} cannot be used.");
    }
}
