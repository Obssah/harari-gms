<?php

namespace App\Actions\Sms;

use App\Domain\Sms\InboundSms;
use App\Ports\KeyManager;
use Illuminate\Support\Facades\Cache;

/**
 * Takes one authentic message from the aggregator's webhook (ADR-0036
 * point 2; part a).
 *
 * A message is handled once: its id, with the aggregator's name, is kept
 * as a keyed hash under the key manager's `sms-inbound` key for 24 hours,
 * so an aggregator's retry, or a replayed call, is acknowledged and not
 * handled again. Nothing else about the message is kept: not the sender's
 * number, not its words.
 *
 * Part a stops there. The keywords (part b) and filing by text (part c)
 * take the message from here.
 */
final class ReceiveSms
{
    public const REPLAY_SECONDS = 86400;

    public function __construct(private readonly KeyManager $keys) {}

    /**
     * Whether this is the first time the message came; false for a replay.
     */
    public function handle(string $provider, InboundSms $message): bool
    {
        $seen = 'sms-inbound:seen:'.$this->keys->hmac('sms-inbound', $provider."\n".$message->messageId);

        return Cache::add($seen, true, self::REPLAY_SECONDS);
    }
}
