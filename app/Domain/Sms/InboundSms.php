<?php

namespace App\Domain\Sms;

/**
 * One text message to the short code, as the aggregator's webhook gave it
 * (ADR-0036 point 2). Part a keeps none of it: the message id becomes a
 * keyed hash in the replay record, and the sender and the words are only
 * held in memory for parts b and c.
 */
final readonly class InboundSms
{
    public function __construct(
        public string $messageId,
        #[\SensitiveParameter] public string $sender,
        #[\SensitiveParameter] public string $text,
    ) {}

    public function __debugInfo(): array
    {
        return ['messageId' => $this->messageId, 'sender' => '[sealed]', 'text' => '[sealed]'];
    }
}
