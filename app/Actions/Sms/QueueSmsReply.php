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
 *
 * A status reply carries its detail (the public stage and the expected
 * date), sealed under the same data key as the number and wiped with it
 * (part b2). The reply to a filing by text carries the receipt and the
 * PIN the same way (part c1).
 */
final class QueueSmsReply
{
    public const HELP = 'help';

    public const STATUS = 'status';

    public const STATUS_REFUSED = 'status_refused';

    public const STATUS_LOCKED = 'status_locked';

    public const STATUS_MANY = 'status_many';

    public const STOPPED = 'stopped';

    public const FILE_MENU = 'file_menu';

    public const FILE_ASK = 'file_ask';

    public const FILE_LIMIT = 'file_limit';

    public const FILED = 'filed';

    public const CALL_QUEUED = 'call_queued';

    public function __construct(private readonly VaultCipher $vault) {}

    /**
     * @param  array<string, string|bool|null>|null  $detail  a status reply's stage and expected date, or a filing's receipt, PIN and whether the complaint was cut
     */
    public function handle(string $kind, #[\SensitiveParameter] string $number, ?string $locale = null, #[\SensitiveParameter] ?array $detail = null): string
    {
        $sealed = $this->vault->seal([
            'contact_enc' => $number,
            'detail_enc' => $detail === null ? null : json_encode($detail, JSON_THROW_ON_ERROR),
        ], VaultCipher::CONTACT_KEK, 'messaging.sms_replies');

        return (string) DB::scalar('SELECT citizen.queue_sms_reply(?, ?, ?, ?, ?)', [
            $kind, $locale ?? self::defaultLocale(), $sealed['wrapped_dek'], $sealed['fields']['contact_enc'], $sealed['fields']['detail_enc'],
        ]);
    }

    public static function defaultLocale(): string
    {
        $locale = (string) config('app.locale');

        return in_array($locale, Locales::all(), true) ? $locale : 'am';
    }
}
