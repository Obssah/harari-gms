<?php

namespace App\Actions\Messaging;

use App\Domain\Messaging\ChannelPaused;
use App\Domain\Messaging\DeliveryResult;
use App\Domain\Messaging\GatewayNotConfigured;
use App\Domain\Messaging\NoticeMessage;
use App\Support\Crypto\VaultCipher;
use App\Support\Messaging\NoticeGateways;
use App\Support\Messaging\SmsReplyRenderer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends the replies to text messages (ADR-0036; part b1; Q288). Runs on
 * the sender, as gms_worker, which alone holds contact-kek.
 *
 * 1. The sms gateway must exist, and the channel must not be paused,
 *    before anything is claimed.
 * 2. messaging.claim_sms_replies gives up the replies older than an hour,
 *    then claims the due ones.
 * 3. For each: the number is opened here, the text is rendered and sent,
 *    and messaging.record_sms_reply records the try. Sent or given up, the
 *    sealed number, and a status reply's sealed detail, are wiped.
 *
 * Nothing here logs or keeps the number or the text.
 */
final class SendSmsReplies
{
    public function __construct(
        private readonly NoticeGateways $gateways,
        private readonly SmsReplyRenderer $renderer,
        private readonly VaultCipher $vault,
    ) {}

    /**
     * @return array{claimed: int, sent: int, retried: int, failed: int}
     *
     * @throws ChannelPaused when an administrator has paused SMS (D16)
     * @throws GatewayNotConfigured when SMS has no gateway
     */
    public function handle(int $limit = 50): array
    {
        if ((bool) DB::scalar("SELECT config.channel_paused('sms')")) {
            throw new ChannelPaused('An administrator has paused sms; the SMS replies wait.');
        }
        $gateway = $this->gateways->for('sms');

        /** @var list<object{id: string, kind: string, locale: string, wrapped_dek: string, contact_enc: string, detail_enc: ?string, hotline: ?string}> $rows */
        $rows = DB::transaction(fn (): array => DB::select(
            'SELECT id, kind, locale, wrapped_dek, contact_enc, detail_enc, hotline FROM messaging.claim_sms_replies(?)',
            [$limit],
        ));

        $result = ['claimed' => count($rows), 'sent' => 0, 'retried' => 0, 'failed' => 0];

        foreach ($rows as $row) {
            try {
                $opened = $this->vault->open($row->wrapped_dek, [
                    'contact_enc' => $row->contact_enc,
                    'detail_enc' => $row->detail_enc,
                ], VaultCipher::CONTACT_KEK, 'messaging.sms_replies');
                $detail = $opened['detail_enc'] === null ? null : json_decode($opened['detail_enc'], true, 4, JSON_THROW_ON_ERROR);
                $text = $this->renderer->render($row->kind, $row->locale, $row->hotline, is_array($detail) ? $detail : null);
                $answer = $gateway->send(new NoticeMessage((string) Str::uuid7(), (string) $opened['contact_enc'], $text, false));
            } catch (Throwable) {
                $answer = DeliveryResult::failed('gateway_error');
            } finally {
                unset($opened, $detail, $text);
            }

            $status = (string) DB::transaction(fn (): mixed => DB::scalar(
                'SELECT messaging.record_sms_reply(?::uuid, ?)',
                [$row->id, $answer->accepted],
            ));
            $result[match ($status) {
                'sent' => 'sent',
                'queued' => 'retried',
                default => 'failed',
            }]++;
        }

        return $result;
    }
}
