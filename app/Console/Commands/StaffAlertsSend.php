<?php

namespace App\Console\Commands;

use App\Actions\Messaging\SendStaffAlerts;
use App\Domain\Messaging\ChannelPaused;
use App\Domain\Messaging\GatewayNotConfigured;
use Illuminate\Console\Command;

/**
 * Every minute, on the sender (issue #204): sends the due staff alerts on
 * each channel this deployment enables (GMS_NOTICE_CHANNELS, as for
 * citizen notices; none by default). A channel an administrator has
 * paused (D16; issue #268) is skipped with a warning.
 */
final class StaffAlertsSend extends Command
{
    protected $signature = 'gms:staff-alerts-send {--limit=50 : Alerts per channel and run}';

    protected $description = 'Send the due content-free staff alerts on the enabled channels.';

    public function handle(SendStaffAlerts $send): int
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
