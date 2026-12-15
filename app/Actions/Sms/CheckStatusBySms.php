<?php

namespace App\Actions\Sms;

use App\Actions\Citizen\ViewCase;
use App\Actions\Intake\OpenReceipt;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Intake\ReceiptOutcome;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * `STATUS <receipt> <PIN>` (ADR-0036 point 5; part b2; issue #1014).
 *
 * - The receipt is opened through OpenReceipt, as on the website
 *   (ADR-0017): the same check character, the same lockout, and each try
 *   counts against the receipt. The receipt may be sent with spaces or
 *   dashes; the PIN is the last word.
 * - Opened, the reply gives only the public stage and the expected
 *   decision date, when there is one. Never the category, the office, a
 *   message or a name.
 * - A case in discreet mode now gets the same reply as a wrong PIN. A
 *   receipt that opens more than one case points to the website.
 *
 * @return array{0: string, 1: array{stage: string, expected_by: ?string}|null} the reply's kind and detail
 */
final class CheckStatusBySms
{
    public function __construct(
        private readonly OpenReceipt $receipts,
        private readonly ViewCase $cases,
    ) {}

    /**
     * @return array{0: string, 1: array{stage: string, expected_by: ?string}|null} the reply's kind and detail
     */
    public function handle(#[\SensitiveParameter] string $text): array
    {
        $words = preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY);
        if (! is_array($words) || count($words) < 3) {
            return [QueueSmsReply::STATUS_REFUSED, null];
        }

        $pin = (string) array_pop($words);
        array_shift($words);
        $result = $this->receipts->handle(implode('', $words), $pin);

        if ($result->outcome === ReceiptOutcome::Locked) {
            return [QueueSmsReply::STATUS_LOCKED, null];
        }
        if ($result->outcome !== ReceiptOutcome::Opened || $result->proofs === []) {
            return [QueueSmsReply::STATUS_REFUSED, null];
        }

        try {
            foreach ($result->proofs as $caseId => $proof) {
                if ($this->discreet((string) $caseId, $proof)) {
                    return [QueueSmsReply::STATUS_REFUSED, null];
                }
            }

            if (count($result->proofs) > 1) {
                return [QueueSmsReply::STATUS_MANY, null];
            }

            $caseId = (string) array_key_first($result->proofs);
            $case = $this->cases->handle($caseId, $result->proofs[$caseId]);
        } catch (CaseNotFound) {
            return [QueueSmsReply::STATUS_REFUSED, null];
        }

        return [QueueSmsReply::STATUS, ['stage' => $case['public_stage'], 'expected_by' => $case['expected_by']]];
    }

    /**
     * @throws CaseNotFound for a proof that does not open the case
     */
    private function discreet(string $caseId, string $proof): bool
    {
        try {
            return (bool) DB::transaction(fn (): mixed => DB::scalar(
                'SELECT citizen.sms_case_discreet(?::uuid, ?)',
                [$caseId, $proof],
            ));
        } catch (QueryException $e) {
            if ($e->getCode() === 'P0002') {
                throw new CaseNotFound('No such case.', previous: $e);
            }

            throw $e;
        }
    }
}
