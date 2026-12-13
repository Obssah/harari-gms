<?php

namespace App\Actions\Intake;

use Illuminate\Support\Facades\DB;

/**
 * Every ten minutes, on the worker (C14; ADR-0030; #623): wipes the sealed
 * receipts no display took within 10 minutes, deletes them a day later,
 * and retires the displays unseen for 30 days or never enrolled.
 */
final class TidyDeskDisplays
{
    /** @return int how many receipts were wiped or deleted, and displays retired */
    public function __invoke(): int
    {
        return (int) DB::transaction(fn (): mixed => DB::scalar('SELECT intake.tidy_desk_displays()'));
    }
}
