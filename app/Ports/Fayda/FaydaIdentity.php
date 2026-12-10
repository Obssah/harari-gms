<?php

namespace App\Ports\Fayda;

/**
 * What the GMS keeps from a Fayda sign-in (DPIA §4.2): the pairwise sub,
 * and the name only if the citizen asked for it. Never the FIN, photo,
 * date of birth, address, phone or tokens.
 */
final readonly class FaydaIdentity
{
    public function __construct(
        public string $sub,
        public ?string $name,
    ) {}
}
