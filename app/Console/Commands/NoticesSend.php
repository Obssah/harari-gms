<?php

namespace App\Console\Commands;

use App\Actions\Messaging\SendNotices;
use App\Domain\Messaging\ChannelPaused;
use App\Domain\Messaging\GatewayNotConfigured;
use Illuminate\Console\Command;

/**
 * Every minute, on the sender (issue #148): sends the due notices on each
 * channel this deployment enables (GMS_NOTICE_CHANNELS; none by default).
 * An enabled channel without a gateway fails, and its notices wait. A
 * channel an administrator has paused (D16; issue #268) is skipped with a
 * warning.
 */
final class NoticesSend extends Command
{
    protected $signature = 'gms:notices-send {--limit=50 : Notices per channel and run}';

    protected $description = 'Send the due citizen notices on the enabled channels.';

    public function handle(SendNotices $send): int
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

            $this->info("{$channel}: claimed {$result['claimed']}, sent {$result['sent']}, retried {$result['retried']}, failed {$result['failed']}".($result['paused'] ? ', paused at the contact cap' : '').'.');
            if ($result['paused']) {
                $status = self::FAILURE;
            }
        }

        return $status;
    }
}
