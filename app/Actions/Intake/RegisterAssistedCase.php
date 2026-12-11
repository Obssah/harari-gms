<?php

namespace App\Actions\Intake;

use App\Actions\Cases\TransitionErrors;
use App\Domain\Cases\TransitionRefused;
use App\Domain\Intake\AssistedRegistration;
use App\Domain\Intake\ConfidentialIdentity;
use App\Domain\Intake\ReceiptCode;
use App\Domain\Intake\ReceiptPin;
use App\Domain\Intake\Submission;
use App\Models\StaffUser;
use App\Ports\KeyManager;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;

/**
 * T1 at a desk (screen C14; issue #230; FM-003; Q83): an intake clerk
 * files the citizen's form on the assisted or paper channel, after
 * telling the citizen that the service is free. The citizen types the
 * PIN. As on the citizen site, the receipt is made here, from the CSPRNG,
 * and leaves only in the returned AssistedRegistration, for the citizen
 * alone (threat-model.md TM-5.7); the database gets its HMAC under
 * receipt-pepper and the PIN's Argon2id hash. A confidential filer is
 * sealed before anything leaves this process. The rules are in
 * intake.register_assisted_case.
 */
final class RegisterAssistedCase
{
    public function __construct(
        private readonly KeyManager $keys,
        private readonly SealIdentity $seal,
    ) {}

    /**
     * @throws InvalidArgumentException when the form, the PIN, the office or the notice is wrong
     * @throws TransitionRefused when the person is not an intake clerk for that office
     * @throws JsonException
     */
    public function handle(
        StaffUser $clerk,
        Submission $submission,
        #[\SensitiveParameter] string $pin,
        string $officeId,
        bool $freeNoticeGiven,
        ?ConfidentialIdentity $confidential = null,
        ?string $sourceIp = null,
    ): AssistedRegistration {
        if (! $submission->atDesk) {
            throw new InvalidArgumentException('A desk filing uses the assisted or paper channel.');
        }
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

        try {
            $row = StaffContext::run($clerk->id, fn (): mixed => DB::selectOne(
                'SELECT case_id, reference, notice_tag FROM intake.register_assisted_case(?::jsonb, ?, ?, ?::jsonb, ?::uuid, ?::boolean, ?::inet)',
                [
                    json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    $this->keys->hmac('receipt-pepper', $receipt->normalised()),
                    ReceiptPin::hash($pin),
                    $vault === null ? null : json_encode($vault, JSON_THROW_ON_ERROR),
                    $officeId,
                    $freeNoticeGiven ? 'true' : 'false',
                    $sourceIp,
                ],
            ));
        } catch (QueryException $e) {
            $answers = FilingErrors::answers($e);
            $category = FilingErrors::category($e);

            throw match (true) {
                $answers !== null => new InvalidArgumentException("The answers do not fit the questionnaire ({$answers}).", previous: $e),
                $category !== null => new InvalidArgumentException("The case cannot be filed on this category ({$category}).", previous: $e),
                default => TransitionErrors::map($e, 'register_assisted_case'),
            };
        }

        return new AssistedRegistration(
            caseId: (string) $row->case_id,
            reference: (string) $row->reference,
            noticeTag: (string) $row->notice_tag,
            receipt: $receipt,
        );
    }
}
