<?php

/* Ported from obssa/harari-pp-portal@6af9413b6fc4ceeb35a81f5b16f3ee4ffe316f53:app/Domain/Health/Checks/QueueBacklogCheck.php. Changes: namespace App\Support\Health\Checks; asks the queue connection (Valkey, ADR-0004) for its pending jobs and the creation time of the oldest, across the named queues, instead of reading the database `jobs` table. */

namespace App\Support\Health\Checks;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Spatie\Health\Checks\Check;
use Spatie\Health\Checks\Result;

/**
 * How long the oldest waiting job has waited (issue #102). A job waiting
 * long means the workers stopped or cannot keep up. Delayed jobs are not
 * waiting yet and do not count.
 */
final class QueueBacklogCheck extends Check
{
    private int $warnAfterMinutes = 15;

    private int $failAfterMinutes = 60;

    private ?string $connection = null;

    /** @var list<string> */
    private array $queues = ['default'];

    public function warnAfterMinutes(int $minutes): self
    {
        $this->warnAfterMinutes = $minutes;

        return $this;
    }

    public function failAfterMinutes(int $minutes): self
    {
        $this->failAfterMinutes = $minutes;

        return $this;
    }

    public function connection(?string $connection): self
    {
        $this->connection = $connection;

        return $this;
    }

    /**
     * @param  list<string>  $queues
     */
    public function onQueues(array $queues): self
    {
        $this->queues = $queues;

        return $this;
    }

    public function run(): Result
    {
        $queue = Queue::connection($this->connection);
        $now = CarbonImmutable::now()->getTimestamp();
        $count = 0;
        $oldest = null;

        foreach ($this->queues as $name) {
            $count += (int) $queue->pendingSize($name);
            $created = $queue->creationTimeOfOldestPendingJob($name);
            if (is_numeric($created)) {
                $oldest = $oldest === null ? (int) $created : min($oldest, (int) $created);
            }
        }

        $minutes = $oldest === null ? 0 : intdiv(max(0, $now - $oldest), 60);
        $result = Result::make()->meta(['waiting' => $count, 'oldest_minutes' => $minutes])->shortSummary("{$count} / {$minutes} min");

        return match (true) {
            $minutes >= $this->failAfterMinutes => $result->failed("The oldest of {$count} waiting jobs has waited {$minutes} minutes."),
            $minutes >= $this->warnAfterMinutes => $result->warning("The oldest of {$count} waiting jobs has waited {$minutes} minutes."),
            default => $result->ok(),
        };
    }
}
