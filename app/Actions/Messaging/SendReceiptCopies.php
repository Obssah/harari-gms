<?php

namespace App\Actions\Messaging;

use App\Domain\Messaging\ChannelPaused;
use App\Domain\Messaging\DeliveryResult;
use App\Domain\Messaging\GatewayNotConfigured;
use App\Domain\Messaging\NoticeMessage;
use App\Support\Crypto\VaultCipher;
use App\Support\Messaging\NoticeGateways;
use App\Support\Messaging\ReceiptCopyRenderer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends the opt-in receipt copies due on one channel (notifications.md
 * §5.4; issue #362; Q141). Runs on the sender, as gms_worker, which alone
 * holds contact-kek.
 *
 * 1. The channel's gateway must exist, and the channel must not be paused,
 *    before anything is claimed.
 * 2. messaging.claim_receipt_copies gives up the copies older than an hour
 *    or now in discreet mode, then claims the due ones (audited).
 * 3. For each: the address and the receipt are opened here, the text is
 *    rendered and sent, and messaging.record_receipt_copy records the try.
 *    Sent or given up, the sealed fields are wiped.
 *
 * The gateway gets a fresh reference each time, never the case. Nothing
 * here logs or keeps the address, the receipt or the text.
 */
final class SendReceiptCopies
{
    public function __construct(
        private readonly NoticeGateways $gateways,
        private readonly ReceiptCopyRenderer $renderer,
        private readonly VaultCipher $vault,
    ) {}

    /**
     * @return array{claimed: int, sent: int, retried: int, failed: int}
     *
     * @throws ChannelPaused when an administrator has paused the channel (D16)
     * @throws GatewayNotConfigured when the channel has no gateway
     * @throws \InvalidArgumentException for a channel with no sender
     */
    public function handle(string $channel, int $limit = 50): array
    {
        if (! in_array($channel, SendNotices::CHANNELS, true)) {
            throw new \InvalidArgumentException("No sender for {$channel} yet.");
        }
        if ((bool) DB::scalar('SELECT config.channel_paused(?)', [$channel])) {
            throw new ChannelPaused("An administrator has paused {$channel}; its receipt copies wait.");
        }
        $gateway = $this->gateways->for($channel);

        /** @var list<object{case_id: string, locale: string, wrapped_dek: string, contact_enc: string, receipt_enc: string}> $rows */
        $rows = DB::transaction(fn (): array => DB::select(
            'SELECT case_id, locale, wrapped_dek, contact_enc, receipt_enc FROM messaging.claim_receipt_copies(?, ?)',
            [$limit, $channel],
        ));

        $result = ['claimed' => count($rows), 'sent' => 0, 'retried' => 0, 'failed' => 0];

        foreach ($rows as $row) {
            try {
                $opened = $this->vault->open(
                    $row->wrapped_dek,
                    ['contact_enc' => $row->contact_enc, 'receipt_enc' => $row->receipt_enc],
                    VaultCipher::CONTACT_KEK,
                    'messaging.receipt_copies',
                );
                $text = $this->renderer->render($row->locale, (string) $opened['receipt_enc']);
                $answer = $gateway->send(new NoticeMessage((string) Str::uuid7(), (string) $opened['contact_enc'], $text, false));
            } catch (Throwable) {
                $answer = DeliveryResult::failed('gateway_error');
            } finally {
                unset($opened, $text);
            }

            $status = (string) DB::transaction(fn (): mixed => DB::scalar(
                'SELECT messaging.record_receipt_copy(?::uuid, ?)',
                [$row->case_id, $answer->accepted],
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
