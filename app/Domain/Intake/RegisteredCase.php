<?php

namespace App\Domain\Intake;

use DateTimeImmutable;

/**
 * What screen A15 shows once: the receipt, the notice tag and the
 * reference, plus a proof so the citizen can open the case at once. The
 * receipt exists nowhere else; it must never be logged or stored.
 */
final readonly class RegisteredCase
{
    public function __construct(
        public string $caseId,
        public string $reference,
        public string $noticeTag,
        #[\SensitiveParameter] public ReceiptCode $receipt,
        public string $proof,
        public DateTimeImmutable $proofExpiresAt,
    ) {}
}
