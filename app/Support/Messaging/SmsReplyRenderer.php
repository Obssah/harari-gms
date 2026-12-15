<?php

namespace App\Support\Messaging;

use App\Actions\Sms\QueueSmsReply;
use App\Support\Calendar\EthiopianCalendar;
use App\Support\Locale\Locales;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * The text of a reply to a text message (ADR-0036 point 3; part b1), in
 * the reply's language down the usual fallback. The help reply gives only
 * the GMS hotline, when one is shown, and the website. A status reply
 * (part b2) gives only the public stage and the expected date; the
 * refusals say nothing about the receipt. The replies of a filing by text
 * (part c1) number the languages by their own names, ask for the
 * complaint, and give back the receipt and the PIN; no reply says what the
 * complaint said. The D08 templates and each language's keyword aliases
 * follow; Harari and Afaan Oromoo texts come from the human translators.
 */
final class SmsReplyRenderer
{
    public function __construct(private readonly EthiopianCalendar $calendar) {}

    /**
     * @param  array<string, mixed>|null  $detail  a status reply's public stage and expected date, or a filing's receipt and PIN
     */
    public function render(string $kind, string $locale, ?string $hotline, ?array $detail = null): string
    {
        $site = (string) config('gms.citizen_host');

        return match ($kind) {
            QueueSmsReply::HELP => $hotline === null || $hotline === ''
                ? __('sms.reply.help_site', ['site' => $site], $locale)
                : __('sms.reply.help', ['hotline' => $hotline, 'site' => $site], $locale),
            QueueSmsReply::STATUS => $this->status($detail, $locale, $site),
            QueueSmsReply::STATUS_REFUSED => __('sms.reply.status_refused', [], $locale),
            QueueSmsReply::STATUS_LOCKED => __('sms.reply.status_locked', ['site' => $site], $locale),
            QueueSmsReply::STATUS_MANY => __('sms.reply.status_many', ['site' => $site], $locale),
            QueueSmsReply::STOPPED => __('sms.reply.stopped', ['site' => $site], $locale),
            QueueSmsReply::FILE_MENU => __('sms.reply.file_menu', ['languages' => self::menu()], $locale),
            QueueSmsReply::FILE_ASK => __('sms.reply.file_ask', ['site' => $site], $locale),
            QueueSmsReply::FILE_LIMIT => __('sms.reply.file_limit', ['site' => $site], $locale),
            QueueSmsReply::FILED => $this->filed($detail, $locale, $site),
            QueueSmsReply::CALL_QUEUED => __('sms.reply.call_queued', ['site' => $site], $locale),
            default => throw new InvalidArgumentException("No SMS reply of kind {$kind}."),
        };
    }

    /**
     * The languages by their own names, numbered in the order a reply
     * chooses them: "1 ሐረሪ 2 Afaan Oromoo 3 አማርኛ 4 English".
     */
    public static function menu(): string
    {
        $items = [];
        foreach (Locales::all() as $i => $locale) {
            $items[] = ($i + 1).' '.Locales::nativeName($locale);
        }

        return implode(' ', $items);
    }

    /**
     * The receipt and the PIN of a filing by text; a cut complaint says so.
     *
     * @param  array<string, mixed>|null  $detail
     */
    private function filed(?array $detail, string $locale, string $site): string
    {
        $receipt = is_string($detail['receipt'] ?? null) ? $detail['receipt'] : '';
        $pin = is_string($detail['pin'] ?? null) ? $detail['pin'] : '';
        if (preg_match('/^[0-9A-Z*~$=-]{5,40}$/', $receipt) !== 1 || preg_match('/^[0-9]{6}$/', $pin) !== 1) {
            throw new InvalidArgumentException('A filing reply needs its receipt and PIN.');
        }

        return __(($detail['cut'] ?? false) === true ? 'sms.reply.filed_cut' : 'sms.reply.filed',
            ['receipt' => $receipt, 'pin' => $pin, 'site' => $site], $locale);
    }

    /**
     * The public stage, by its label on the tracking page, and the expected
     * date in the leading calendar only, so the reply stays short.
     *
     * @param  array<string, mixed>|null  $detail
     */
    private function status(?array $detail, string $locale, string $site): string
    {
        $stage = is_string($detail['stage'] ?? null) ? $detail['stage'] : '';
        if (preg_match('/^[a-z_]{1,40}$/', $stage) !== 1) {
            throw new InvalidArgumentException('A status reply needs its stage.');
        }
        $label = __("track.stage.{$stage}", [], $locale);
        $expected = is_string($detail['expected_by'] ?? null) ? $detail['expected_by'] : null;

        if ($expected === null) {
            return __('sms.reply.status', ['stage' => $label, 'site' => $site], $locale);
        }

        $only = config('gms.calendar.primary') === EthiopianCalendar::GREGORIAN ? EthiopianCalendar::GREGORIAN : EthiopianCalendar::ETHIOPIAN;

        return __('sms.reply.status_by', [
            'stage' => $label,
            'date' => $this->calendar->format(CarbonImmutable::parse($expected), $locale, only: $only),
            'site' => $site,
        ], $locale);
    }
}
