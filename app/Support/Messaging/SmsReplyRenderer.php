<?php

namespace App\Support\Messaging;

use App\Actions\Sms\QueueSmsReply;
use InvalidArgumentException;

/**
 * The text of a reply to a text message (ADR-0036 point 3; part b1), in
 * the reply's language down the usual fallback. It carries no case
 * content: the help reply gives only the GMS hotline, when one is shown,
 * and the website. The D08 templates and each language's keyword aliases
 * follow; Harari and Afaan Oromoo texts come from the human translators.
 */
final class SmsReplyRenderer
{
    public function render(string $kind, string $locale, ?string $hotline): string
    {
        if ($kind !== QueueSmsReply::HELP) {
            throw new InvalidArgumentException("No SMS reply of kind {$kind}.");
        }

        $site = (string) config('gms.citizen_host');

        return $hotline === null || $hotline === ''
            ? __('sms.reply.help_site', ['site' => $site], $locale)
            : __('sms.reply.help', ['hotline' => $hotline, 'site' => $site], $locale);
    }
}
