<?php

namespace App\Console\Commands;

use App\Actions\Messaging\SendAccountMails;
use App\Domain\Messaging\ChannelPaused;
use App\Domain\Messaging\GatewayNotConfigured;
use Illuminate\Console\Command;

/**
 * Every minute, on the sender (ADR-0046; issue #1127): e-mails the codes
 * and notices of citizen accounts. Only where this deployment sends email
 * (GMS_NOTICE_CHANNELS). Paused email is skipped with a warning; a code
 * not sent within its 15 minutes is given up, and the citizen asks again.
 */
final class AccountMailsSend extends Command
{
    protected $signature = 'gms:account-mails-send {--limit=50 : Mails per run}';

    protected $description = 'E-mail the codes and notices of citizen accounts.';

    public function handle(SendAccountMails $send): int
    {
        /** @var list<string> $channels */
        $channels = (array) config('gms.notice_channels');
        if (! in_array(SendAccountMails::CHANNEL, $channels, true)) {
            $this->warn('This deployment sends no email; the account mails wait.');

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

        $this->info("Account mails: claimed {$result['claimed']}, sent {$result['sent']}, failed {$result['failed']}, skipped {$result['skipped']}.");

        return self::SUCCESS;
    }
}
