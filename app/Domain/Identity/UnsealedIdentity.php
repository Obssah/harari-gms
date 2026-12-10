<?php

namespace App\Domain\Identity;

/**
 * What one unseal reveals, once, to the requester (C12). Never stored,
 * logged, cached or put in a session (threat-model.md §6.4).
 */
final readonly class UnsealedIdentity
{
    public function __construct(
        #[\SensitiveParameter] public string $name,
        #[\SensitiveParameter] public ?string $representedPerson,
    ) {}
}
