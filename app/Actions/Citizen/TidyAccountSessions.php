<?php

namespace App\Actions\Citizen;

use Illuminate\Support\Facades\DB;

/** Daily, on the worker (issue #374; Q147): deletes sessions 30 days after they end. */
final class TidyAccountSessions
{
    /** @return int how many sessions were deleted */
    public function __invoke(): int
    {
        return (int) DB::transaction(fn (): mixed => DB::scalar('SELECT identity.tidy_citizen_sessions()'));
    }
}
