<?php

namespace App\Console\Commands;

use App\Actions\Messaging\SendReceiptCopies;
use App\Domain\Messaging\ChannelPaused;
use App\Domain\Messaging\GatewayNotConfigured;
use Illuminate\Console\Command;

/**
 * Every minute, on the sender (issue #362; notifications.md §5.4): sends
 * the opt-in receipt copies on each channel this deployment enables
 * (GMS_NOTICE_CHANNELS), like the notices. A paused channel is skipped
 * with a warning; its copies wait, and are given up after an hour.
 */
final class ReceiptCopiesSend extends Command
{
    protected $signature = 'gms:receipt-copies-send {--limit=50 : Copies per channel and run}';

    protected $description = 'Send the opt-in receipt copies on the enabled channels.';

    public function handle(SendReceiptCopies $send): int
    {
        $limit = max(1, min(500, (int) $this->option('limit')));
        /** @var list<string> $channels */
        $channels = (array) config('gms.notice_channels');
        $status = self::SUCCESS;

        foreach ($channels as $channel) {
            try {
                $result = $send->handle($channel, $limit);
            } catch (ChannelPaused $e) {
                $this->warn($e->getMessage());

                continue;
            } catch (GatewayNotConfigured|\InvalidArgumentException $e) {
                $this->error($e->getMessage());
                $status = self::FAILURE;

                continue;
            }

            $this->info("{$channel}: claimed {$result['claimed']}, sent {$result['sent']}, retried {$result['retried']}, failed {$result['failed']}.");
        }

        return $status;
    }
}
