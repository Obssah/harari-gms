<?php

namespace App\Actions\Sms;

use App\Domain\Sms\InboundSms;
use App\Domain\Sms\SmsKeyword;
use App\Ports\KeyManager;
use App\Support\Locale\Locales;
use App\Support\Messaging\SmsStopList;
use Illuminate\Support\Facades\Cache;

/**
 * Takes one authentic message from the aggregator's webhook (ADR-0036
 * points 2, 3 and 6; parts a and b1).
 *
 * - A message is handled once: its id, with the aggregator's name, is kept
 *   as a keyed hash under the key manager's `sms-inbound` key for 24
 *   hours, so an aggregator's retry, or a replayed call, is acknowledged
 *   and not handled again.
 * - The first word chooses the answer. `HELP` gets the help reply.
 *   `STATUS <receipt> <PIN>` gets the case's public stage (part b2;
 *   CheckStatusBySms), and is not tried once the number has had its
 *   replies for the day. `STOP` puts the number on the stop list for text
 *   notices and gets one confirmation (part b3; SmsStopList). Any other
 *   text gets the help reply at most once a day per number.
 * - `GMS` starts a filing (part c1; FileBySms): the reply numbers the four
 *   languages; the number chosen gets the request for the complaint in
 *   that language; the next message is the complaint. The filing is held
 *   open for 30 minutes between steps, as a step and a language under the
 *   HMAC of the number, never the words. While the complaint is awaited,
 *   a message is a keyword only when it is the keyword alone, or STATUS
 *   with a receipt and a PIN (Q292); anything else is the complaint.
 *   `CALL` comes in part c2; until then it ends the filing and counts as
 *   other text.
 * - A number gets at most 10 replies a day and 3 filings a day. A filing
 *   over the limit is not filed, and only the first of the day gets a
 *   reply. The counters are keyed by an HMAC of the number and end after
 *   24 hours.
 *
 * The number is kept only sealed in the reply, for the sender (Q288);
 * the words are never kept.
 */
final class ReceiveSms
{
    public const REPLAY_SECONDS = 86400;

    public const REPLIES_PER_DAY = 10;

    public const FILINGS_PER_DAY = 3;

    public const FILING_SECONDS = 1800;

    public const LANGUAGE = 'language';

    public const COMPLAINT = 'complaint';

    public function __construct(
        private readonly KeyManager $keys,
        private readonly QueueSmsReply $replies,
        private readonly CheckStatusBySms $status,
        private readonly SmsStopList $stops,
        private readonly FileBySms $file,
    ) {}

    /**
     * Whether this is the first time the message came; false for a replay.
     */
    public function handle(string $provider, InboundSms $message): bool
    {
        $seen = 'sms-inbound:seen:'.$this->keys->hmac('sms-inbound', $provider."\n".$message->messageId);

        if (! Cache::add($seen, true, self::REPLAY_SECONDS)) {
            return false;
        }

        $number = $this->keys->hmac('sms-inbound', "number\n".$message->sender);
        $keyword = SmsKeyword::of($message->text);
        $filing = 'sms-inbound:filing:'.$number;
        $step = Cache::get($filing);

        if (is_array($step) && ($step['step'] ?? null) === self::COMPLAINT && ! self::keywordDuringComplaint($keyword, $message->text)) {
            Cache::forget($filing);
            $this->file($number, $message->sender, $message->text, (string) ($step['locale'] ?? ''));

            return true;
        }

        if (is_array($step) && ($step['step'] ?? null) === self::LANGUAGE && $keyword === null) {
            $locale = self::chosenLocale($message->text);
            if ($locale !== null) {
                Cache::put($filing, ['step' => self::COMPLAINT, 'locale' => $locale], self::FILING_SECONDS);
                if ($this->replyAllowed($number)) {
                    $this->replies->handle(QueueSmsReply::FILE_ASK, $message->sender, $locale);
                }

                return true;
            }
        }

        if ($keyword === SmsKeyword::Gms) {
            Cache::put($filing, ['step' => self::LANGUAGE], self::FILING_SECONDS);
            if ($this->replyAllowed($number)) {
                $this->replies->handle(QueueSmsReply::FILE_MENU, $message->sender);
            }

            return true;
        }

        if ($keyword === SmsKeyword::Call) {
            Cache::forget($filing);
        }

        if ($keyword === SmsKeyword::Status) {
            if ($this->replyAllowed($number)) {
                [$kind, $detail] = $this->status->handle($message->text);
                $this->replies->handle($kind, $message->sender, detail: $detail);
            }

            return true;
        }

        if ($keyword === SmsKeyword::Stop) {
            $this->stops->stop($message->sender);
            if ($this->replyAllowed($number)) {
                $this->replies->handle(QueueSmsReply::STOPPED, $message->sender);
            }

            return true;
        }

        if ($keyword !== SmsKeyword::Help && ! Cache::add('sms-inbound:help-once:'.$number, true, self::REPLAY_SECONDS)) {
            return true;
        }

        if ($this->replyAllowed($number)) {
            $this->replies->handle(QueueSmsReply::HELP, $message->sender);
        }

        return true;
    }

    /**
     * Files the complaint, within 3 filings a day; only the first refusal
     * of the day is answered. A filing that could get no reply is not
     * filed, since the reply carries its receipt.
     */
    private function file(string $number, #[\SensitiveParameter] string $sender, #[\SensitiveParameter] string $text, string $locale): void
    {
        if (! in_array($locale, Locales::all(), true)) {
            return;
        }

        $key = 'sms-inbound:filings:'.$number;
        Cache::add($key, 0, self::REPLAY_SECONDS);
        if ((int) Cache::increment($key) > self::FILINGS_PER_DAY) {
            if (Cache::add('sms-inbound:filing-refused:'.$number, true, self::REPLAY_SECONDS) && $this->replyAllowed($number)) {
                $this->replies->handle(QueueSmsReply::FILE_LIMIT, $sender, $locale);
            }

            return;
        }

        if ($this->replyAllowed($number)) {
            $this->file->handle($sender, $text, $locale);
        }
    }

    /**
     * While a complaint is awaited, a message is a keyword only when it is
     * the keyword alone, or STATUS with at most a receipt in four groups
     * and a PIN (Q292).
     */
    private static function keywordDuringComplaint(?SmsKeyword $keyword, #[\SensitiveParameter] string $text): bool
    {
        if ($keyword === null) {
            return false;
        }
        $words = count(preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: []);

        return $keyword === SmsKeyword::Status ? $words <= 7 : $words === 1;
    }

    /**
     * The language a reply to the menu chose: its number, 1 to 4, in the
     * order of the menu.
     */
    private static function chosenLocale(#[\SensitiveParameter] string $text): ?string
    {
        $choice = trim($text);
        if (preg_match('/^[1-9]$/', $choice) !== 1) {
            return null;
        }

        return Locales::all()[(int) $choice - 1] ?? null;
    }

    private function replyAllowed(string $number): bool
    {
        $key = 'sms-inbound:replies:'.$number;
        Cache::add($key, 0, self::REPLAY_SECONDS);

        return (int) Cache::increment($key) <= self::REPLIES_PER_DAY;
    }
}
