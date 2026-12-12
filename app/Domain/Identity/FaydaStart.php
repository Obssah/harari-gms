<?php

namespace App\Domain\Identity;

use DateTimeImmutable;

/**
 * The start of a Fayda sign-in (issue #386; Q152): the eSignet address to
 * open, and the sealed flow to send back with the code. The flow holds the
 * state, nonce and PKCE verifier, so it never leaves the device in the clear.
 */
final readonly class FaydaStart
{
    public function __construct(
        public string $authorizationUrl,
        #[\SensitiveParameter] public string $flow,
        public DateTimeImmutable $expiresAt,
    ) {}
}
