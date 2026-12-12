<?php

namespace App\Domain\Identity;

use DateTimeImmutable;

/**
 * A session just started by a right sign-in code (issue #374; Q147). The
 * token is shown to the citizen once; only its SHA-256 is kept.
 * $failedTries counts the wrong codes tried on the number since the last
 * sign-in, so the citizen can spot someone else trying (TM-3.3).
 */
final readonly class AccountSession
{
    public function __construct(
        public string $accountId,
        public string $sessionId,
        #[\SensitiveParameter] public string $token,
        public DateTimeImmutable $expiresAt,
        public int $failedTries,
    ) {}
}
