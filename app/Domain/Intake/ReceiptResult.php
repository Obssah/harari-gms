<?php

namespace App\Domain\Intake;

use DateTimeImmutable;

final readonly class ReceiptResult
{
    /**
     * @param  array<string, string>  $proofs  case id => proof, valid until $expiresAt
     */
    public function __construct(
        public ReceiptOutcome $outcome,
        public array $proofs = [],
        public ?DateTimeImmutable $expiresAt = null,
        public ?DateTimeImmutable $lockedUntil = null,
    ) {}
}
