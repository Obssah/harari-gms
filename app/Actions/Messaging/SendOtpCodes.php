<?php

namespace App\Actions\Messaging;

use App\Domain\Messaging\ChannelPaused;
use App\Domain\Messaging\DeliveryResult;
use App\Domain\Messaging\GatewayNotConfigured;
use App\Domain\Messaging\NoticeMessage;
use App\Support\Crypto\VaultCipher;
use App\Support\Messaging\NoticeGateways;
use App\Support\Messaging\OtpCodeRenderer;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends the phone OTP codes waiting, by SMS (notifications.md §9; issue
 * #372; Q145, Q146). Runs on the sender, as gms_worker, which alone holds
 * contact-kek.
 *
 * 1. SMS must have a gateway and not be paused before anything is claimed.
 * 2. messaging.claim_otp_codes claims the live codes not yet sent.
 * 3. For each: the number and the code are opened here, the text rendered
 *    and sent, and messaging.record_otp_code records it. Sent or not, the
 *    sealed number and code are wiped; a failed code is given up, as a
 *    retry would come too late, and the citizen asks again.
 *
 * OTPs ignore quiet hours and discreet mode: the citizen just asked. A
 * code used or spent between the claim and the record is skipped. The
 * gateway gets a fresh reference each time. Nothing here logs or keeps the
 * number, the code or the text.
 */
final class SendOtpCodes
{
    public const CHANNEL = 'sms';

    public function __construct(
        private readonly NoticeGateways $gateways,
        private readonly OtpCodeRenderer $renderer,
        private readonly VaultCipher $vault,
    ) {}

    /**
     * @return array{claimed: int, sent: int, failed: int, skipped: int}
     *
     * @throws ChannelPaused when an administrator has paused SMS (D16)
     * @throws GatewayNotConfigured when SMS has no gateway
     */
    public function handle(int $limit = 50): array
    {
        if ((bool) DB::scalar('SELECT config.channel_paused(?)', [self::CHANNEL])) {
            throw new ChannelPaused('An administrator has paused sms; the codes wait for their 5 minutes.');
        }
        $gateway = $this->gateways->for(self::CHANNEL);

        /** @var list<object{id: string, locale: string, wrapped_dek: string, phone_enc: string, code_enc: string}> $rows */
        $rows = DB::transaction(fn (): array => DB::select(
            'SELECT id, locale, wrapped_dek, phone_enc, code_enc FROM messaging.claim_otp_codes(?)',
            [$limit],
        ));

        $result = ['claimed' => count($rows), 'sent' => 0, 'failed' => 0, 'skipped' => 0];

        foreach ($rows as $row) {
            try {
                $opened = $this->vault->open(
                    $row->wrapped_dek,
                    ['phone_enc' => $row->phone_enc, 'code_enc' => $row->code_enc],
                    VaultCipher::CONTACT_KEK,
                    'identity.otp_challenges',
                );
                $text = $this->renderer->render($row->locale, (string) $opened['code_enc']);
                $answer = $gateway->send(new NoticeMessage((string) Str::uuid7(), (string) $opened['phone_enc'], $text, false));
            } catch (Throwable) {
                $answer = DeliveryResult::failed('gateway_error');
            } finally {
                unset($opened, $text);
            }

            try {
                $status = (string) DB::transaction(fn (): mixed => DB::scalar(
                    'SELECT messaging.record_otp_code(?::uuid, ?)',
                    [$row->id, $answer->accepted],
                ));
            } catch (QueryException $e) {
                if (($e->errorInfo[0] ?? null) !== '55000') {
                    throw $e;
                }
                $status = 'skipped';
            }
            $result[match ($status) {
                'sent' => 'sent',
                'skipped' => 'skipped',
                default => 'failed',
            }]++;
        }

        return $result;
    }
}
