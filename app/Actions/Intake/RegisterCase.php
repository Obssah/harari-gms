<?php

namespace App\Actions\Intake;

use App\Domain\Intake\ReceiptCode;
use App\Domain\Intake\ReceiptPin;
use App\Domain\Intake\RegisteredCase;
use App\Domain\Intake\Submission;
use App\Ports\KeyManager;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;

/**
 * T1 from the citizen site (domain-model.md §1.3; data-model.md §5.3).
 *
 * The receipt is made here, from the CSPRNG, and leaves only in the
 * returned RegisteredCase. The database gets its HMAC under receipt-pepper
 * and the PIN's Argon2id hash, and does the rest in one transaction:
 * the case, its answers, the receipt and the audit event (#66).
 */
final class RegisterCase
{
    public function __construct(private readonly KeyManager $keys) {}

    /**
     * @throws InvalidArgumentException when the PIN breaks the rules (Q43)
     * @throws JsonException
     */
    public function handle(Submission $submission, #[\SensitiveParameter] string $pin): RegisteredCase
    {
        if (! ReceiptPin::isAcceptable($pin)) {
            throw new InvalidArgumentException('The PIN must be 6 to 64 characters, and not a simple run or repeat.');
        }

        $receipt = ReceiptCode::generate();

        $row = DB::selectOne(
            'SELECT case_id, reference, notice_tag, proof, expires_at FROM citizen.register_case(?::jsonb, ?, ?)',
            [
                json_encode($submission->toPayload(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                $this->keys->hmac('receipt-pepper', $receipt->normalised()),
                ReceiptPin::hash($pin),
            ],
        );

        return new RegisteredCase(
            caseId: (string) $row->case_id,
            reference: (string) $row->reference,
            noticeTag: (string) $row->notice_tag,
            receipt: $receipt,
            proof: (string) $row->proof,
            proofExpiresAt: new DateTimeImmutable((string) $row->expires_at),
        );
    }
}
