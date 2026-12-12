<?php

namespace App\Domain\Identity;

use DateTimeImmutable;

/**
 * One case of the signed-in account (A25; issue #378; Q148), with an
 * account proof that opens it on the citizen.* case functions until
 * $proofExpiresAt.
 */
final readonly class MyCase
{
    public function __construct(
        public string $caseId,
        public string $reference,
        public string $publicStage,
        public DateTimeImmutable $filedAt,
        public string $proof,
        public DateTimeImmutable $proofExpiresAt,
    ) {}
}
