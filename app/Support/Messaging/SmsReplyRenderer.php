<?php

namespace App\Support\Messaging;

use App\Actions\Sms\QueueSmsReply;
use App\Support\Calendar\EthiopianCalendar;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * The text of a reply to a text message (ADR-0036 point 3; part b1), in
 * the reply's language down the usual fallback. The help reply gives only
 * the GMS hotline, when one is shown, and the website. A status reply
 * (part b2) gives only the public stage and the expected date; the
 * refusals say nothing about the receipt. The D08 templates and each language's keyword aliases
 * follow; Harari and Afaan Oromoo texts come from the human translators.
 */
final class SmsReplyRenderer
{
    public function __construct(private readonly EthiopianCalendar $calendar) {}

    /**
     * @param  array{stage?: mixed, expected_by?: mixed}|null  $detail  a status reply's public stage and expected date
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
            default => throw new InvalidArgumentException("No SMS reply of kind {$kind}."),
        };
    }

    /**
     * The public stage, by its label on the tracking page, and the expected
     * date in the leading calendar only, so the reply stays short.
     *
     * @param  array{stage?: mixed, expected_by?: mixed}|null  $detail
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
