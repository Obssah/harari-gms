<?php

namespace App\Actions\Sms;

use App\Domain\Sms\InboundSms;
use App\Domain\Sms\SmsKeyword;
use App\Ports\KeyManager;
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
 *   text gets the help reply at most once a day per number. `GMS` and
 *   `CALL` are answered by later parts; until then they count as other
 *   text.
 * - A number gets at most 10 replies a day. The counters are keyed by an
 *   HMAC of the number and end after 24 hours.
 *
 * The number is kept only sealed in the reply, for the sender (Q288);
 * the words are never kept.
 */
final class ReceiveSms
{
    public const REPLAY_SECONDS = 86400;

    public const REPLIES_PER_DAY = 10;

    public function __construct(
        private readonly KeyManager $keys,
        private readonly QueueSmsReply $replies,
        private readonly CheckStatusBySms $status,
        private readonly SmsStopList $stops,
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

    private function replyAllowed(string $number): bool
    {
        $key = 'sms-inbound:replies:'.$number;
        Cache::add($key, 0, self::REPLAY_SECONDS);

        return (int) Cache::increment($key) <= self::REPLIES_PER_DAY;
    }
}
