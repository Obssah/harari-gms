<?php

namespace App\Console\Commands;

use App\Actions\Messaging\TidyAccountMails;
use App\Actions\Messaging\TidyOtpCodes;
use Illuminate\Console\Command;

/**
 * Hourly, on the worker (issue #372; Q145): wipes what spent phone OTP
 * codes no longer need, and deletes the codes older than 2 days. The same
 * for the mails of citizen accounts (ADR-0046; issue #1127).
 */
final class OtpTidy extends Command
{
    protected $signature = 'gms:otp-tidy';

    protected $description = 'Wipe spent phone OTP codes and delete those older than 2 days.';

    public function handle(TidyOtpCodes $tidy, TidyAccountMails $mails): int
    {
        $this->info('Deleted '.$tidy().' codes older than 2 days.');
        $this->info('Deleted '.$mails().' account mails older than 2 days.');

        return self::SUCCESS;
    }
}
