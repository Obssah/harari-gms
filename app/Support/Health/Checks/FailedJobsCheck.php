<?php

/* Ported from obssa/harari-pp-portal@6af9413b6fc4ceeb35a81f5b16f3ee4ffe316f53:app/Domain/Health/Checks/FailedJobsCheck.php. Changes: namespace App\Support\Health\Checks; counts through Laravel's failed-job store, whatever its driver, instead of the `failed_jobs` table. */

namespace App\Support\Health\Checks;

use Illuminate\Queue\Failed\CountableFailedJobProvider;
use Illuminate\Queue\Failed\FailedJobProviderInterface;
use Spatie\Health\Checks\Check;
use Spatie\Health\Checks\Result;

/**
 * Background jobs that gave up (issue #102): a few call for a look, many
 * for action. They stay listed until retried or removed.
 */
final class FailedJobsCheck extends Check
{
    private int $warnAt = 1;

    private int $failAt = 10;

    public function warnWhenAtLeast(int $count): self
    {
        $this->warnAt = $count;

        return $this;
    }

    public function failWhenAtLeast(int $count): self
    {
        $this->failAt = $count;

        return $this;
    }

    public function run(): Result
    {
        /** @var FailedJobProviderInterface $failer */
        $failer = app('queue.failer');
        $failed = $failer instanceof CountableFailedJobProvider ? $failer->count() : count($failer->ids());
        $result = Result::make()->meta(['failed' => $failed])->shortSummary((string) $failed);

        return match (true) {
            $failed >= $this->failAt => $result->failed("{$failed} background jobs failed."),
            $failed >= $this->warnAt => $result->warning("{$failed} background jobs failed."),
            default => $result->ok(),
        };
    }
}
