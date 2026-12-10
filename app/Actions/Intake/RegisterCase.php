<?php

namespace App\Actions\Intake;

use App\Domain\Intake\ConfidentialIdentity;
use App\Domain\Intake\ReceiptCode;
use App\Domain\Intake\ReceiptPin;
use App\Domain\Intake\RegisteredCase;
use App\Domain\Intake\Submission;
use App\Ports\KeyManager;
use App\Support\Crypto\VaultCipher;
use DateTimeImmutable;
use Illuminate\Database\QueryException;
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
 *
 * A confidential filing (#74) seals the name, and the represented person
 * for a representative, under vault-kek, and the contact under
 * contact-kek, before anything leaves this process. The case keeps only
 * an opaque filer_ref.
 */
final class RegisterCase
{
    public function __construct(
        private readonly KeyManager $keys,
        private readonly VaultCipher $vault,
    ) {}

    /**
     * @throws InvalidArgumentException when the PIN breaks the rules (Q43)
     * @throws QueryException when the database refuses the filing, for example an unknown woreda (23503)
     * @throws JsonException
     */
    public function handle(Submission $submission, #[\SensitiveParameter] string $pin, ?ConfidentialIdentity $confidential = null): RegisteredCase
    {
        if (! ReceiptPin::isAcceptable($pin)) {
            throw new InvalidArgumentException('The PIN must be 6 to 64 characters, and not a simple run or repeat.');
        }

        $receipt = ReceiptCode::generate();
        $payload = $submission->toPayload();
        $vault = null;

        if ($confidential !== null) {
            $payload['identity_mode'] = 'confidential';
            $payload['filed_by'] = $confidential->representedPerson !== null ? 'representative' : 'self';
            $vault = $this->seal($confidential);
        }

        $row = DB::selectOne(
            'SELECT case_id, reference, notice_tag, proof, expires_at FROM citizen.register_case(?::jsonb, ?, ?, ?::jsonb)',
            [
                json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                $this->keys->hmac('receipt-pepper', $receipt->normalised()),
                ReceiptPin::hash($pin),
                $vault === null ? null : json_encode($vault, JSON_THROW_ON_ERROR),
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

    /**
     * @return array<string, mixed> the p_vault argument of citizen.register_case
     */
    private function seal(ConfidentialIdentity $identity): array
    {
        $entry = $this->vault->seal(
            ['name_enc' => $identity->name, 'represented_person_enc' => $identity->representedPerson],
            VaultCipher::VAULT_KEK,
            'identity.vault_entries',
        );

        $vault = array_filter($entry['fields'], fn (?string $v): bool => $v !== null) + ['wrapped_dek' => $entry['wrapped_dek']];

        if ($identity->contactChannel !== null && $identity->contact !== null) {
            $contact = $this->vault->seal(['contact_enc' => $identity->contact], VaultCipher::CONTACT_KEK, 'identity.vault_contacts');
            $vault['contact'] = [
                'channel' => $identity->contactChannel,
                'contact_enc' => $contact['fields']['contact_enc'],
                'wrapped_dek' => $contact['wrapped_dek'],
            ];
        }

        return $vault;
    }
}
