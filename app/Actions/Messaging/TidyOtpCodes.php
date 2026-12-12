<?php

namespace App\Actions\Messaging;

use Illuminate\Support\Facades\DB;

/**
 * Hourly, on the worker (issue #372; Q145): wipes what spent phone OTP
 * codes no longer need, and deletes the codes older than 2 days.
 */
final class TidyOtpCodes
{
    /** @return int how many codes were deleted */
    public function __invoke(): int
    {
        return (int) DB::transaction(fn (): mixed => DB::scalar('SELECT identity.tidy_otp_challenges()'));
    }
}
