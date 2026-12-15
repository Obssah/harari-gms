<?php

namespace App\Support\Messaging;

use App\Adapters\SmsGateway\FakeSmsGateway;
use App\Ports\SmsGateway;

/**
 * The aggregator whose webhook this deployment takes (config
 * gms.sms_inbound; ADR-0036 part a). None by default: with none, the
 * webhook answers as if it did not exist. "fake" is for tests and staging
 * only and needs its shared secret; no real adapter exists until the
 * aggregator is chosen (Q13).
 */
final class InboundSmsGateway
{
    public function __construct(
        private readonly ?string $adapter,
        #[\SensitiveParameter] private readonly string $secret,
        private readonly bool $production,
    ) {}

    public function current(): ?SmsGateway
    {
        return match (true) {
            $this->adapter === 'fake' && ! $this->production && $this->secret !== '' => new FakeSmsGateway($this->secret),
            default => null,
        };
    }
}
