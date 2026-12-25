<?php

namespace App\Domain\Cases;

/**
 * An identified filer's contact, opened for the assigned officer (issue
 * #382; Q150). The name is null until the citizen gives one.
 *
 * $phoneProved is false for a number typed at sign-up that no SMS code
 * ever proved (ADR-0046; issue #1141): it may belong to someone else.
 */
final readonly class IdentifiedFiler
{
    public function __construct(
        public string $phone,
        public ?string $name,
        public bool $phoneProved = false,
    ) {}
}
