<?php

namespace App\Console\Commands;

use App\Actions\Ai\IgnoreUnansweredSuggestions;
use Illuminate\Console\Command;

/**
 * Daily, on the worker (issue #301; Q111): undecided AI suggestions on
 * closed cases, or older than 14 days, are counted as ignored.
 */
final class AiIgnoreUnanswered extends Command
{
    protected $signature = 'gms:ai-ignore-unanswered';

    protected $description = 'Count undecided AI suggestions on closed or old cases as ignored.';

    public function handle(IgnoreUnansweredSuggestions $ignore): int
    {
        $this->info("Marked {$ignore->handle()} suggestion(s) as ignored.");

        return self::SUCCESS;
    }
}
