<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Hourly, on the worker (issue #372; Q145): wipes what spent phone OTP
 * codes no longer need, and deletes the codes older than 2 days.
 */
final class OtpTidy extends Command
{
    protected $signature = 'gms:otp-tidy';

    protected $description = 'Wipe spent phone OTP codes and delete those older than 2 days.';

    public function handle(): int
    {
        $gone = (int) DB::transaction(fn (): mixed => DB::scalar('SELECT identity.tidy_otp_challenges()'));
        $this->info("Deleted {$gone} codes older than 2 days.");

        return self::SUCCESS;
    }
}
