<?php

namespace App\Actions\Messaging;

use App\Domain\Messaging\ChannelPaused;
use App\Domain\Messaging\DeliveryResult;
use App\Domain\Messaging\GatewayNotConfigured;
use App\Domain\Messaging\NoticeMessage;
use App\Domain\Messaging\StaffSiteAddressMissing;
use App\Support\Crypto\VaultCipher;
use App\Support\Messaging\NoticeGateways;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * E-mails each new staff account's invitation link to the joiner
 * (ADR-0033; Q225; issue #795), and each sign-in reset's link to the
 * person reset, with its own subject and text (ADR-0034; issue #805). Runs on the sender, as gms_worker, which
 * alone holds contact-kek, like the receipt copies (Q141).
 *
 * 1. The staff site address must be set, the email gateway must exist and
 *    email must not be paused, before anything is claimed.
 * 2. access.claim_staff_invitations gives up those that can no longer be
 *    used, then claims the due ones (audited).
 * 3. For each: the address and the token are opened here, the e-mail is
 *    written and sent, and access.record_staff_invitation records the try.
 *    Sent or given up, the sealed copy is wiped.
 *
 * The link is in the body only, never the subject. Nothing here logs or
 * keeps the address, the token or the text.
 */
final class SendStaffInvitations
{
    public const CHANNEL = 'email';

    public function __construct(
        private readonly NoticeGateways $gateways,
        private readonly VaultCipher $vault,
    ) {}

    /**
     * @return array{claimed: int, sent: int, retried: int, failed: int}
     *
     * @throws StaffSiteAddressMissing when GMS_STAFF_URL is empty or not usable
     * @throws ChannelPaused when an administrator has paused email (D16)
     * @throws GatewayNotConfigured when email has no gateway
     */
    public function handle(int $limit = 50): array
    {
        $base = self::staffSite();
        if ((bool) DB::scalar('SELECT config.channel_paused(?)', [self::CHANNEL])) {
            throw new ChannelPaused('An administrator has paused email; the staff invitations wait.');
        }
        $gateway = $this->gateways->for(self::CHANNEL);

        /** @var list<object{id: string, wrapped_dek: string, contact_enc: string, token_enc: string, kind: string}> $rows */
        $rows = DB::transaction(fn (): array => DB::select(
            'SELECT id, wrapped_dek, contact_enc, token_enc, kind FROM access.claim_staff_invitations(?)',
            [$limit],
        ));

        $result = ['claimed' => count($rows), 'sent' => 0, 'retried' => 0, 'failed' => 0];

        foreach ($rows as $row) {
            try {
                $opened = $this->vault->open(
                    $row->wrapped_dek,
                    ['contact_enc' => $row->contact_enc, 'token_enc' => $row->token_enc],
                    VaultCipher::CONTACT_KEK,
                    'access.staff_invitations',
                );
                $answer = $gateway->send(new NoticeMessage(
                    (string) Str::uuid7(),
                    (string) $opened['contact_enc'],
                    $row->kind === 'reset'
                        ? self::resetText($base.'/invitation/'.$opened['token_enc'])
                        : self::text($base.'/invitation/'.$opened['token_enc']),
                    false,
                    $row->kind === 'reset' ? self::resetSubject() : self::subject(),
                ));
            } catch (Throwable) {
                $answer = DeliveryResult::failed('gateway_error');
            } finally {
                unset($opened);
            }

            $status = (string) DB::transaction(fn (): mixed => DB::scalar(
                'SELECT access.record_staff_invitation(?::uuid, ?)',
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

    public static function subject(): string
    {
        return __('Your Harari GMS staff account');
    }

    /** The e-mail's text, with the link the joiner opens once. */
    public static function text(#[\SensitiveParameter] string $link): string
    {
        return __("A Harari GMS staff account has been made for you.\n\nTo choose your password, open this link within 24 hours. It works once:\n:link\n\nThen sign in on the staff site and set up an authenticator app.\n\nIf you did not expect this e-mail, do not open the link, and tell your administrator.", ['link' => $link]);
    }

    public static function resetSubject(): string
    {
        return __('Your Harari GMS sign-in was reset');
    }

    /** The e-mail's text after a sign-in reset, with the link the person opens once. */
    public static function resetText(#[\SensitiveParameter] string $link): string
    {
        return __("Two administrators have reset the sign-in of your Harari GMS staff account. Your old password, authenticator app and recovery codes no longer work. Your roles have not changed.\n\nTo choose a new password, open this link within 24 hours. It works once:\n:link\n\nThen sign in on the staff site and set up your authenticator app again.\n\nIf you did not ask for this, do not open the link, and call your administrator.", ['link' => $link]);
    }

    /**
     * The staff site's address, without a trailing slash: an absolute URL
     * with no path, query or fragment, and https in production.
     *
     * @throws StaffSiteAddressMissing
     */
    public static function staffSite(): string
    {
        $url = rtrim((string) config('gms.staff_url'), '/');
        $parts = parse_url($url);
        $scheme = is_array($parts) ? ($parts['scheme'] ?? '') : '';
        $usable = is_array($parts)
            && isset($parts['host'])
            && ! isset($parts['path']) && ! isset($parts['query']) && ! isset($parts['fragment']) && ! isset($parts['user'])
            && ($scheme === 'https' || ($scheme === 'http' && ! app()->isProduction()));

        if (! $usable) {
            throw new StaffSiteAddressMissing('Set GMS_STAFF_URL to the staff site address (https://host) on the sender; the staff invitations wait.');
        }

        return $url;
    }
}
