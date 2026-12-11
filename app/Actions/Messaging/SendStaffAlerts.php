<?php

namespace App\Actions\Messaging;

use App\Domain\Messaging\ChannelPaused;
use App\Domain\Messaging\DeliveryResult;
use App\Domain\Messaging\GatewayNotConfigured;
use App\Domain\Messaging\NoticeMessage;
use App\Support\Messaging\NoticeGateways;
use App\Support\Messaging\StaffAlertRenderer;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Sends the due staff alerts on one channel (issue #204; notifications.md
 * §6; Q68-Q70). Runs on the sender, as gms_worker.
 *
 * 1. The channel's gateway must exist before anything is claimed, so an
 *    unconfigured channel claims nothing and its alerts wait (and are
 *    cancelled once stale).
 * 2. messaging.claim_staff_alerts cancels the alerts that may no longer go
 *    and claims the due ones, each with the person's current contact and
 *    language.
 * 3. For each: the count is rendered, the gateway sends, and
 *    messaging.record_staff_alert_attempt records the try.
 *
 * Nothing here logs or keeps a contact or a text.
 */
final class SendStaffAlerts
{
    public const CHANNELS = ['sms', 'email'];

    public function __construct(
        private readonly NoticeGateways $gateways,
        private readonly StaffAlertRenderer $renderer,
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
        if (! in_array($channel, self::CHANNELS, true)) {
            throw new \InvalidArgumentException("No staff alerts on {$channel}.");
        }
        if ((bool) DB::scalar('SELECT config.channel_paused(?)', [$channel])) {
            throw new ChannelPaused("An administrator has paused {$channel}; its alerts wait.");
        }
        $gateway = $this->gateways->for($channel);

        /** @var list<object{id: string, channel: string, locale: string, case_count: int, attempts: int, contact: string}> $rows */
        $rows = DB::transaction(fn (): array => DB::select(
            'SELECT id, channel, locale, case_count, attempts, contact FROM messaging.claim_staff_alerts(?, ?)',
            [$limit, $channel],
        ));

        $result = ['claimed' => count($rows), 'sent' => 0, 'retried' => 0, 'failed' => 0];

        foreach ($rows as $row) {
            try {
                $answer = $gateway->send(new NoticeMessage($row->id, $row->contact, $this->renderer->render($row->locale, $row->case_count), false));
            } catch (Throwable) {
                $answer = DeliveryResult::failed('gateway_error');
            } finally {
                unset($row->contact);
            }

            $status = (string) DB::transaction(fn (): mixed => DB::scalar(
                'SELECT messaging.record_staff_alert_attempt(?::uuid, ?, ?, ?, ?)',
                [$row->id, $gateway->provider(), $answer->accepted, $answer->providerMessageId, $answer->errorCode],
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
