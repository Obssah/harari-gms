<?php

namespace App\Actions\Citizen;

use App\Actions\Cases\TransitionErrors;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Domain\Intake\ContactAddress;
use App\Domain\Intake\ReceiptCode;
use App\Domain\Messaging\ChannelPaused;
use App\Ports\KeyManager;
use App\Support\Crypto\VaultCipher;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The opt-in receipt copy, asked for on the receipt screen A15
 * (notifications.md §5.4; ADR-0017 control 6; issue #362; Q141). The
 * citizen site seals the address and the receipt with contact-kek, which
 * it can wrap with but never unwrap; only the sender opens them. The rules
 * are in citizen.request_receipt_copy: the receipt of this case, within
 * the hour of filing, never in discreet mode, once per case. The copy is
 * in the case's language.
 */
final class ReceiptCopies
{
    public function __construct(
        private readonly KeyManager $keys,
        private readonly VaultCipher $vault,
        private readonly CitizenChannels $channels,
    ) {}

    /**
     * @throws CaseNotFound for an unknown case or a proof that does not open it, alike
     * @throws TransitionNotAllowed when it is not this case's receipt, the hour has passed, or the case is in discreet mode
     * @throws TransitionRefused when a copy was already asked for
     * @throws InvalidArgumentException for a mistyped receipt, an unknown channel, or an address that is not one
     * @throws ChannelPaused for a copy by SMS while an administrator has paused SMS (D16; issue #1108)
     */
    public function request(string $caseId, string $proof, #[\SensitiveParameter] string $receipt, string $channel,
        #[\SensitiveParameter] string $contact): void
    {
        if ($channel === 'sms') {
            $this->channels->assertSmsOpen();
        }
        $code = ReceiptCode::fromInput($receipt) ?? throw new InvalidArgumentException('Not a receipt.');
        $address = ContactAddress::normalise($channel, $contact);

        $lookup = $this->keys->hmac('receipt-pepper', $code->normalised());
        $sealed = $this->vault->seal(
            ['contact_enc' => $address, 'receipt_enc' => $code->display()],
            VaultCipher::CONTACT_KEK,
            'messaging.receipt_copies',
        );

        try {
            DB::transaction(fn () => DB::select(
                'SELECT citizen.request_receipt_copy(?::uuid, ?, ?, ?, ?, ?, ?)',
                [$caseId, $proof, $lookup, $channel, $sealed['wrapped_dek'], $sealed['fields']['contact_enc'], $sealed['fields']['receipt_enc']],
            ));
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, 'receipt_copy');
        }
    }
}
