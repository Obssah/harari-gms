<?php

namespace App\Actions\Messaging;

use Illuminate\Support\Facades\DB;

/**
 * Hourly, on the worker (ADR-0046; issue #1127): wipes the sealed codes of
 * account mails past their 15 minutes, and deletes the mails older than 2
 * days.
 */
final class TidyAccountMails
{
    /** @return int how many mails were deleted */
    public function __invoke(): int
    {
        return (int) DB::transaction(fn (): mixed => DB::scalar('SELECT identity.tidy_account_mails()'));
    }
}
