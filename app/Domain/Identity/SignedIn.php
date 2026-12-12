<?php

namespace App\Domain\Identity;

use DateTimeImmutable;

/** The account behind a live session token (issue #374; Q147). */
final readonly class SignedIn
{
    public function __construct(
        public string $accountId,
        public string $sessionId,
        public DateTimeImmutable $expiresAt,
    ) {}
}
