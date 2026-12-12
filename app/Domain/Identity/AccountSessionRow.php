<?php

namespace App\Domain\Identity;

use DateTimeImmutable;

/** One live session in the citizen's list of sessions (ASVS V7.5; issue #374). */
final readonly class AccountSessionRow
{
    public function __construct(
        public string $sessionId,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $lastUsedAt,
        public DateTimeImmutable $expiresAt,
        public bool $current,
    ) {}
}
