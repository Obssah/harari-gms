<?php

namespace App\Domain\Cases;

/**
 * An identified filer's contact, opened for the assigned officer (issue
 * #382; Q150). The name is null until the citizen gives one.
 */
final readonly class IdentifiedFiler
{
    public function __construct(
        public string $phone,
        public ?string $name,
    ) {}
}
