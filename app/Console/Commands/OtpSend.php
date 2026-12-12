<?php

namespace App\Console\Commands;

use App\Actions\Messaging\SendOtpCodes;
use App\Domain\Messaging\ChannelPaused;
use App\Domain\Messaging\GatewayNotConfigured;
use Illuminate\Console\Command;

/**
 * Every minute, on the sender (issue #372; notifications.md §9): sends the
 * phone OTP codes waiting, by SMS, when this deployment enables SMS
 * (GMS_NOTICE_CHANNELS). Paused SMS is skipped with a warning.
 */
final class OtpSend extends Command
{
    protected $signature = 'gms:otp-send {--limit=50 : Codes per run}';

    protected $description = 'Send the phone OTP codes waiting, by SMS.';

    public function handle(SendOtpCodes $send): int
    {
        if (! in_array(SendOtpCodes::CHANNEL, (array) config('gms.notice_channels'), true)) {
            $this->warn('SMS is not enabled here; no codes are sent.');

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

        $this->info("sms: claimed {$result['claimed']}, sent {$result['sent']}, failed {$result['failed']}, skipped {$result['skipped']}.");

        return self::SUCCESS;
    }
}
