<?php

namespace App\Console\Commands;

use App\Actions\Messaging\SendStaffInvitations;
use App\Domain\Messaging\ChannelPaused;
use App\Domain\Messaging\GatewayNotConfigured;
use App\Domain\Messaging\StaffSiteAddressMissing;
use Illuminate\Console\Command;

/**
 * Every minute, on the sender (ADR-0033; Q225; issue #795): e-mails the
 * invitation links of new staff accounts. Only where this deployment
 * sends email (GMS_NOTICE_CHANNELS). Paused email is skipped with a
 * warning; the invitations wait, and those that expire are given up.
 */
final class StaffInvitationsSend extends Command
{
    protected $signature = 'gms:staff-invitations-send {--limit=50 : Invitations per run}';

    protected $description = 'E-mail the invitation links of new staff accounts.';

    public function handle(SendStaffInvitations $send): int
    {
        /** @var list<string> $channels */
        $channels = (array) config('gms.notice_channels');
        if (! in_array(SendStaffInvitations::CHANNEL, $channels, true)) {
            $this->warn('This deployment sends no email; the staff invitations wait.');

            return self::SUCCESS;
        }

        try {
            $result = $send->handle(max(1, min(500, (int) $this->option('limit'))));
        } catch (ChannelPaused $e) {
            $this->warn($e->getMessage());

            return self::SUCCESS;
        } catch (StaffSiteAddressMissing|GatewayNotConfigured $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Staff invitations: claimed {$result['claimed']}, sent {$result['sent']}, retried {$result['retried']}, failed {$result['failed']}.");

        return self::SUCCESS;
    }
}
