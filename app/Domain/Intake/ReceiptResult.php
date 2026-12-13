<?php

namespace App\Domain\Intake;

use DateTimeImmutable;

final readonly class ReceiptResult
{
    /**
     * @param  array<string, string>  $proofs  case id => proof, valid until $expiresAt
     * @param  int  $failedSinceOpen  wrong PINs tried since the receipt was last opened (TM-3.3)
     */
    public function __construct(
        public ReceiptOutcome $outcome,
        public array $proofs = [],
        public ?DateTimeImmutable $expiresAt = null,
        public ?DateTimeImmutable $lockedUntil = null,
        public int $failedSinceOpen = 0,
    ) {}
}
