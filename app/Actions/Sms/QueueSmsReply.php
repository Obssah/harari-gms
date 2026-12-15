<?php

namespace App\Actions\Sms;

use App\Support\Crypto\VaultCipher;
use App\Support\Locale\Locales;
use Illuminate\Support\Facades\DB;

/**
 * Puts one reply to a text message in messaging.sms_replies (ADR-0036;
 * part b1; Q288). The number is sealed here with contact-kek, which the
 * citizen site can wrap with but not open; the sender opens it, sends the
 * reply and wipes it. The reply is in the deployment's default language
 * until the citizen chooses one in a filing (Q289).
 */
final class QueueSmsReply
{
    public const HELP = 'help';

    public function __construct(private readonly VaultCipher $vault) {}

    public function handle(string $kind, #[\SensitiveParameter] string $number, ?string $locale = null): string
    {
        $sealed = $this->vault->seal(['contact_enc' => $number], VaultCipher::CONTACT_KEK, 'messaging.sms_replies');

        return (string) DB::scalar('SELECT citizen.queue_sms_reply(?, ?, ?, ?)', [
            $kind, $locale ?? self::defaultLocale(), $sealed['wrapped_dek'], $sealed['fields']['contact_enc'],
        ]);
    }

    public static function defaultLocale(): string
    {
        $locale = (string) config('app.locale');

        return in_array($locale, Locales::all(), true) ? $locale : 'am';
    }
}
