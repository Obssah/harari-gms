<?php

namespace App\Console\Commands;

use App\Actions\Messaging\SendSmsReplies;
use App\Domain\Messaging\ChannelPaused;
use App\Domain\Messaging\GatewayNotConfigured;
use Illuminate\Console\Command;

/**
 * Every minute, on the sender (ADR-0036; part b1): sends the replies to
 * text messages, while this deployment sends SMS (GMS_NOTICE_CHANNELS).
 * A paused channel is skipped with a warning; its replies wait, and are
 * given up after an hour.
 */
final class SmsRepliesSend extends Command
{
    protected $signature = 'gms:sms-replies-send {--limit=50 : Replies per run}';

    protected $description = 'Send the replies to text messages to the short code.';

    public function handle(SendSmsReplies $send): int
    {
        if (! in_array('sms', (array) config('gms.notice_channels'), true)) {
            $this->info('SMS is not sent on this deployment.');

            return self::SUCCESS;
        }

        try {
            $result = $send->handle(max(1, min(500, (int) $this->option('limit'))));
        } catch (ChannelPaused $e) {
            $this->warn($e->getMessage());

            return self::SUCCESS;
        } catch (GatewayNotConfigured $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("sms replies: claimed {$result['claimed']}, sent {$result['sent']}, retried {$result['retried']}, failed {$result['failed']}.");

        return self::SUCCESS;
    }
}
