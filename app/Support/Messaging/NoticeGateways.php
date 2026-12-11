<?php

namespace App\Support\Messaging;

use App\Adapters\NoticeGateway\FakeNoticeGateway;
use App\Adapters\NoticeGateway\MailNoticeGateway;
use App\Domain\Messaging\GatewayNotConfigured;
use App\Ports\NoticeGateway;
use Illuminate\Contracts\Mail\Mailer;

/**
 * The gateway for each outside channel on this deployment
 * (config gms.notice_gateways). None by default: a channel without one
 * fails closed. SMS has no real adapter until the aggregator is chosen
 * (Q13); "fake" is for tests and staging only.
 */
final class NoticeGateways
{
    /** @var array<string, NoticeGateway> */
    private array $resolved = [];

    /**
     * @param  array<string, ?string>  $config  channel => adapter name
     */
    public function __construct(
        private readonly array $config,
        private readonly bool $production,
        private readonly Mailer $mailer,
        private readonly string $mailFrom,
    ) {}

    /**
     * @throws GatewayNotConfigured
     */
    public function for(string $channel): NoticeGateway
    {
        return $this->resolved[$channel] ??= $this->make($channel);
    }

    private function make(string $channel): NoticeGateway
    {
        $adapter = $this->config[$channel] ?? null;

        return match (true) {
            $adapter === 'fake' && ! $this->production => new FakeNoticeGateway,
            $adapter === 'mail' && $channel === 'email' && $this->mailFrom !== '' => new MailNoticeGateway($this->mailer, $this->mailFrom),
            default => throw new GatewayNotConfigured("No notice gateway for {$channel} on this deployment."),
        };
    }
}
