<?php

namespace App\Actions\Messaging;

use App\Domain\Messaging\ChannelPaused;
use App\Domain\Messaging\DeliveryResult;
use App\Domain\Messaging\GatewayNotConfigured;
use App\Domain\Messaging\Notice;
use App\Domain\Messaging\NoticeMessage;
use App\Support\Crypto\VaultCipher;
use App\Support\Messaging\NoticeGateways;
use App\Support\Messaging\NoticeRenderer;
use App\Support\Messaging\SmsStopList;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Sends the due notices on one channel (notifications.md §7; issue #148).
 * Runs on the sender, as gms_worker, which alone holds contact-kek.
 *
 * 1. The channel's gateway must exist before anything is claimed, so an
 *    unconfigured channel reads no contact and its notices wait.
 * 2. messaging.claim_notices claims the due notices still allowed.
 * 3. For each: identity.notification_contact gives the sealed contact
 *    (audited), opened here with contact-kek; the text is rendered; the
 *    gateway sends; messaging.record_attempt records the try, which sends
 *    a failure back to the queue with back-off.
 * 4. At the contact cap (53400, Q53) the batch stops; the claimed notices
 *    left are taken back after 15 minutes.
 * 5. An SMS number that replied STOP since SMS was chosen for the case is
 *    not sent to: SMS comes off the case's choices (ADR-0036; part b3;
 *    SmsStopList).
 *
 * Nothing here logs or keeps a contact or a text.
 */
final class SendNotices
{
    public const CHANNELS = ['sms', 'email'];

    public function __construct(
        private readonly NoticeGateways $gateways,
        private readonly NoticeRenderer $renderer,
        private readonly VaultCipher $vault,
        private readonly SmsStopList $stops,
    ) {}

    /**
     * @return array{claimed: int, sent: int, retried: int, failed: int, paused: bool}
     *
     * @throws ChannelPaused when an administrator has paused the channel (D16)
     * @throws GatewayNotConfigured when the channel has no gateway
     * @throws \InvalidArgumentException for a channel with no sender
     */
    public function handle(string $channel, int $limit = 50): array
    {
        if (! in_array($channel, self::CHANNELS, true)) {
            throw new \InvalidArgumentException("No sender for {$channel} yet.");
        }
        if ((bool) DB::scalar('SELECT config.channel_paused(?)', [$channel])) {
            throw new ChannelPaused("An administrator has paused {$channel}; its notices wait.");
        }
        $gateway = $this->gateways->for($channel);

        /** @var list<object{id: string, case_id: string, channel: string, template_key: string, locale: string, notice_tag: ?string, attempts: int}> $rows */
        $rows = DB::transaction(fn (): array => DB::select(
            'SELECT id, case_id, channel, template_key, locale, notice_tag, attempts FROM messaging.claim_notices(?, ?::text[])',
            [$limit, '{'.$channel.'}'],
        ));

        $result = ['claimed' => count($rows), 'sent' => 0, 'retried' => 0, 'failed' => 0, 'paused' => false];

        foreach ($rows as $row) {
            $notice = new Notice($row->id, $row->case_id, $row->channel, $row->template_key, $row->locale, $row->notice_tag, $row->attempts);

            try {
                $to = $this->contact($notice);
            } catch (QueryException $e) {
                if ($e->getCode() === '53400') {
                    $result['paused'] = true;

                    break;
                }
                // No longer allowed, or no contact: the next claim cancels it.
                $outcome = $this->record($notice, $gateway->provider(), DeliveryResult::failed('not_allowed'));
                $result[$outcome]++;

                continue;
            }

            // The number replied STOP since SMS was chosen for this case
            // (ADR-0036; part b3): SMS comes off the case and the next
            // claim cancels the notice.
            if ($channel === 'sms' && $this->stops->applies($notice->caseId, $to)) {
                unset($to);
                $outcome = $this->record($notice, $gateway->provider(), DeliveryResult::failed('stopped'));
                $result[$outcome]++;

                continue;
            }

            try {
                $answer = $gateway->send(new NoticeMessage($notice->id, $to, $this->renderer->render($notice), $notice->discreet()));
            } catch (Throwable) {
                $answer = DeliveryResult::failed('gateway_error');
            } finally {
                unset($to);
            }

            $outcome = $this->record($notice, $gateway->provider(), $answer);
            $result[$outcome]++;
        }

        return $result;
    }

    private function contact(Notice $notice): string
    {
        /** @var object{contact_enc: string, key_id: string, wrapped_dek: string} $sealed */
        $sealed = DB::transaction(fn (): object => DB::selectOne(
            'SELECT contact_enc, key_id, wrapped_dek FROM identity.notification_contact(?::uuid)',
            [$notice->id],
        ));

        return (string) $this->vault->open($sealed->wrapped_dek, ['contact_enc' => $sealed->contact_enc], $sealed->key_id, 'identity.vault_contacts')['contact_enc'];
    }

    /**
     * @return 'sent'|'retried'|'failed'
     */
    private function record(Notice $notice, string $provider, DeliveryResult $answer): string
    {
        $status = (string) DB::transaction(fn (): mixed => DB::scalar(
            'SELECT messaging.record_attempt(?::uuid, ?, ?, ?, ?)',
            [$notice->id, $provider, $answer->accepted, $answer->providerMessageId, $answer->errorCode],
        ));

        return match ($status) {
            'sent' => 'sent',
            'queued' => 'retried',
            default => 'failed',
        };
    }
}
