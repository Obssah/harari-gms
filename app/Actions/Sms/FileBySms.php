<?php

namespace App\Actions\Sms;

use App\Actions\Intake\RegisterCase;
use App\Domain\Intake\ConfidentialIdentity;
use App\Domain\Intake\ReceiptPin;
use App\Domain\Intake\Submission;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Files the complaint of a filing by text (ADR-0036 point 4; part c1;
 * issue #1018; Q292).
 *
 * - The case is filed through the website's path (RegisterCase), as
 *   confidential, on channel sms, in the language the citizen chose, with
 *   no category or woreda: triage sets them.
 * - The sender's number is sealed as the confidential contact. A text
 *   gives no name, so the sealed name says only that none was given
 *   (Q292); the unseal page (C12) shows that.
 * - The system makes the PIN. The receipt and the PIN go back to the same
 *   number in one reply, sealed with contact-kek in the same transaction
 *   as the filing, so a case filed by text never exists without its
 *   receipt on the way. The sender tries it at once, retries it for an
 *   hour, then wipes it, as for the desk's receipt (ADR-0027).
 * - A complaint over 1,000 characters is cut there, and the reply says so.
 */
final class FileBySms
{
    public const COMPLAINT_MAX = 1000;

    /** What the vault holds for the name of a filer by text, who gives none (Q292). */
    public const NO_NAME = 'No name given: filed by text message';

    public function __construct(
        private readonly RegisterCase $register,
        private readonly QueueSmsReply $replies,
    ) {}

    /**
     * The case id, or null when the message holds no complaint.
     */
    public function handle(#[\SensitiveParameter] string $number, #[\SensitiveParameter] string $text, string $locale): ?string
    {
        $complaint = trim($text);
        $cut = mb_strlen($complaint) > self::COMPLAINT_MAX;
        if ($cut) {
            $complaint = rtrim(mb_substr($complaint, 0, self::COMPLAINT_MAX));
        }

        try {
            $submission = new Submission('sms', $locale, $complaint, $locale);
            $identity = new ConfidentialIdentity(self::NO_NAME, contactChannel: 'sms', contact: $number);
        } catch (InvalidArgumentException) {
            return null;
        }

        $pin = self::pin();

        return DB::transaction(function () use ($submission, $identity, $pin, $number, $locale, $cut): string {
            $registered = $this->register->handle($submission, $pin, $identity);
            $this->replies->handle(QueueSmsReply::FILED, $number, $locale, [
                'receipt' => $registered->receipt->display(),
                'pin' => $pin,
                'cut' => $cut,
            ]);

            return $registered->caseId;
        });
    }

    /**
     * Six digits from the CSPRNG, within the PIN rules (Q43).
     */
    public static function pin(): string
    {
        do {
            $pin = sprintf('%06d', random_int(0, 999999));
        } while (! ReceiptPin::isAcceptable($pin));

        return $pin;
    }
}
