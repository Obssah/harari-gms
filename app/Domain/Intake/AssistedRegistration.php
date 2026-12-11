<?php

namespace App\Domain\Intake;

/**
 * What a desk filing (C14; #230) hands back: the case, and the receipt
 * for the citizen alone. The receipt goes only to the citizen-facing
 * handset or to a slip printed face down, never to the clerk's screen,
 * the page payload or a log, and is never printed again
 * (threat-model.md TM-5.7). There is no proof: the citizen opens the
 * case later on the citizen site with the receipt and PIN.
 */
final readonly class AssistedRegistration
{
    public function __construct(
        public string $caseId,
        public string $reference,
        public string $noticeTag,
        #[\SensitiveParameter] public ReceiptCode $receipt,
    ) {}
}
