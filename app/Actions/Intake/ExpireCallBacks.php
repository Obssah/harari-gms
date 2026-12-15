<?php

namespace App\Actions\Intake;

use Illuminate\Support\Facades\DB;

/**
 * Daily, on the scheduler as the worker (ADR-0036 point 4; part c2; Q293):
 * closes every call-back older than 14 days as expired, and wipes its
 * number.
 */
final class ExpireCallBacks
{
    /** @return int how many were closed */
    public function __invoke(): int
    {
        return (int) DB::transaction(fn (): mixed => DB::scalar('SELECT intake.expire_call_backs()'));
    }
}
