<?php

namespace App\Actions\Cases;

use Illuminate\Support\Facades\DB;

/**
 * The check-in run (issue #327; Q124), daily on the worker, as gms_worker:
 * a content-free notice for each retaliation check-in that has come due.
 * The notices go through the outbox.
 */
final class AskRetaliationCheckins
{
    public function handle(): int
    {
        return (int) DB::transaction(fn () => DB::scalar('SELECT cases.ask_retaliation_checkins()'));
    }
}
