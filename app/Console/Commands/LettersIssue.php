<?php

namespace App\Console\Commands;

use App\Actions\Letters\IssueLetters;
use Illuminate\Console\Command;

/**
 * Every five minutes, on the worker (issue #274): composes and issues the
 * letters that are due (C15, E04). A letter that fails stays claimed and is
 * tried again after 15 minutes; the run then fails, so it is seen.
 */
final class LettersIssue extends Command
{
    protected $signature = 'gms:letters-issue {--limit=50 : Letters per run}';

    protected $description = 'Compose and issue the letters that are due.';

    public function handle(IssueLetters $issue): int
    {
        $result = $issue->handle(max(1, min(100, (int) $this->option('limit'))));
        $this->info("Letters: claimed {$result['claimed']}, issued {$result['issued']}, failed {$result['failed']}.");

        return $result['failed'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
