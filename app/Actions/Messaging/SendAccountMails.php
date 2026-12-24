<?php

namespace App\Actions\Messaging;

use App\Actions\Citizen\MailCodes;
use App\Domain\Messaging\ChannelPaused;
use App\Domain\Messaging\DeliveryResult;
use App\Domain\Messaging\GatewayNotConfigured;
use App\Domain\Messaging\NoticeMessage;
use App\Support\Crypto\VaultCipher;
use App\Support\Messaging\AccountMailRenderer;
use App\Support\Messaging\NoticeGateways;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Sends the mails about citizen accounts (ADR-0046; issue #1127): the
 * code that confirms an address, the code that resets a password, the
 * notice of a changed password. Runs on the sender, as gms_worker, which
 * alone holds contact-kek.
 *
 * 1. Email must have a gateway and not be paused before anything is
 *    claimed.
 * 2. messaging.claim_account_mails gives up the mails too old or for an
 *    address the account no longer has, then claims the rest, each with
 *    the account's own sealed address.
 * 3. For each: the address and the code are opened here, the mail written
 *    and sent, and messaging.record_account_mail records it. Sent or not,
 *    the sealed code is wiped; a failed mail is given up, as a retry would
 *    come too late, and the citizen asks again.
 *
 * A code used or spent between the claim and the record is skipped. The
 * gateway gets a fresh reference each time. Nothing here logs or keeps
 * the address, the code or the text.
 */
final class SendAccountMails
{
    public const CHANNEL = 'email';

    public function __construct(
        private readonly NoticeGateways $gateways,
        private readonly AccountMailRenderer $renderer,
        private readonly VaultCipher $vault,
    ) {}

    /**
     * @return array{claimed: int, sent: int, failed: int, skipped: int}
     *
     * @throws ChannelPaused when an administrator has paused email (D16)
     * @throws GatewayNotConfigured when email has no gateway
     */
    public function handle(int $limit = 50): array
    {
        if ((bool) DB::scalar('SELECT config.channel_paused(?)', [self::CHANNEL])) {
            throw new ChannelPaused('An administrator has paused email; the account codes wait for their 15 minutes.');
        }
        $gateway = $this->gateways->for(self::CHANNEL);

        /** @var list<object{id: string, purpose: string, locale: string, wrapped_dek: string|null, code_enc: string|null, email_dek: string|null, email_sealed: string|null}> $rows */
        $rows = DB::transaction(fn (): array => DB::select(
            'SELECT id, purpose, locale, wrapped_dek, code_enc, email_dek, email_sealed FROM messaging.claim_account_mails(?)',
            [$limit],
        ));

        $result = ['claimed' => count($rows), 'sent' => 0, 'failed' => 0, 'skipped' => 0];

        foreach ($rows as $row) {
            try {
                if ($row->email_dek === null || $row->email_sealed === null) {
                    throw new RuntimeException('The account has no address.');
                }
                $to = (string) $this->vault->open(
                    $row->email_dek,
                    ['email_sealed' => $row->email_sealed],
                    VaultCipher::CONTACT_KEK,
                    'identity.citizen_accounts',
                )['email_sealed'];
                $code = $row->wrapped_dek === null || $row->code_enc === null ? null : (string) $this->vault->open(
                    $row->wrapped_dek,
                    ['code_enc' => $row->code_enc],
                    VaultCipher::CONTACT_KEK,
                    MailCodes::TABLE,
                )['code_enc'];
                if ($code === null && $row->purpose !== 'password_changed') {
                    throw new RuntimeException('The mail has no code.');
                }
                $mail = $this->renderer->render($row->purpose, $row->locale, $code);
                $answer = $gateway->send(new NoticeMessage((string) Str::uuid7(), $to, $mail['text'], false, $mail['subject']));
            } catch (Throwable) {
                $answer = DeliveryResult::failed('gateway_error');
            } finally {
                unset($to, $code, $mail);
            }

            try {
                $status = (string) DB::transaction(fn (): mixed => DB::scalar(
                    'SELECT messaging.record_account_mail(?::uuid, ?)',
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
