<?php

namespace App\Actions\Intake;

use App\Actions\Citizen\AccountSessions;
use App\Domain\Identity\NotSignedIn;
use App\Domain\Intake\ConfidentialIdentity;
use App\Domain\Intake\ReceiptCode;
use App\Domain\Intake\ReceiptPin;
use App\Domain\Intake\RegisteredCase;
use App\Domain\Intake\Submission;
use App\Ports\KeyManager;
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
 *
 * An identified filing (#378; Q148) comes from a signed-in account: the
 * case points at the account, and the proof returned is an account proof.
 * It still gets a receipt and PIN, so it opens without signing in too.
 */
final class RegisterCase
{
    public function __construct(
        private readonly KeyManager $keys,
        private readonly SealIdentity $seal,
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
            $vault = $this->seal->handle($confidential);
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

        return $this->registered($row, $receipt);
    }

    /**
     * T1 for the account of a live sign-in (#378).
     *
     * @throws InvalidArgumentException when the PIN breaks the rules (Q43)
     * @throws NotSignedIn when the token is not a live sign-in
     * @throws QueryException when the database refuses the filing
     * @throws JsonException
     */
    public function handleIdentified(Submission $submission, #[\SensitiveParameter] string $pin, #[\SensitiveParameter] ?string $sessionToken): RegisteredCase
    {
        if (! ReceiptPin::isAcceptable($pin)) {
            throw new InvalidArgumentException('The PIN must be 6 to 64 characters, and not a simple run or repeat.');
        }
        $hash = AccountSessions::hash($sessionToken);
        if ($hash === null) {
            throw new NotSignedIn('Sign in first.');
        }

        $receipt = ReceiptCode::generate();
        $payload = $submission->toPayload();
        $payload['identity_mode'] = 'identified';

        try {
            $bindings = [
                $hash,
                json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                $this->keys->hmac('receipt-pepper', $receipt->normalised()),
                ReceiptPin::hash($pin),
            ];
            $row = DB::transaction(fn () => DB::selectOne(
                'SELECT case_id, reference, notice_tag, proof, expires_at FROM citizen.register_identified_case(?, ?::jsonb, ?, ?)',
                $bindings,
            ));
        } catch (QueryException $e) {
            throw $e->getCode() === '28000' ? new NotSignedIn('Sign in first.', 0, $e) : $e;
        }

        return $this->registered($row, $receipt);
    }

    /** @param object{case_id: string, reference: string, notice_tag: string, proof: string, expires_at: string} $row */
    private function registered(object $row, ReceiptCode $receipt): RegisteredCase
    {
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
