<?php

namespace App\Support\Health\Checks;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Spatie\Health\Checks\Check;
use Spatie\Health\Checks\Result;

/**
 * Whether PostgreSQL is archiving its WAL (ADR-0025): point-in-time
 * recovery, and so the 15-minute recovery point, depends on it. Reads
 * `pg_stat_archiver`, which any role may read. Backups themselves run on
 * the database host, not here.
 */
final class WalArchivingCheck extends Check
{
    private bool $required = false;

    private int $warnAfterMinutes = 24 * 60;

    /**
     * Archiving must be on (production). Elsewhere "off" is fine.
     */
    public function required(bool $required = true): self
    {
        $this->required = $required;

        return $this;
    }

    /**
     * Warn when nothing was archived for this long. A busy system archives
     * every few minutes; a quiet one may not, so the default is a day.
     */
    public function warnAfterMinutes(int $minutes): self
    {
        $this->warnAfterMinutes = $minutes;

        return $this;
    }

    public function run(): Result
    {
        /** @var object{mode: string, archived_count: int|string, last_archived_time: ?string, failed_count: int|string, last_failed_time: ?string} $row */
        $row = DB::selectOne(<<<'SQL'
            SELECT current_setting('archive_mode') AS mode, archived_count, last_archived_time, failed_count, last_failed_time
            FROM pg_stat_archiver
        SQL);

        return self::evaluate([
            'mode' => $row->mode,
            'archived' => (int) $row->archived_count,
            'last_archived' => $row->last_archived_time === null ? null : CarbonImmutable::parse($row->last_archived_time),
            'failed' => (int) $row->failed_count,
            'last_failed' => $row->last_failed_time === null ? null : CarbonImmutable::parse($row->last_failed_time),
        ], $this->required, $this->warnAfterMinutes, CarbonImmutable::now());
    }

    /**
     * @param  array{mode: string, archived: int, last_archived: ?CarbonImmutable, failed: int, last_failed: ?CarbonImmutable}  $stats
     */
    public static function evaluate(array $stats, bool $required, int $warnAfterMinutes, CarbonImmutable $now): Result
    {
        $result = Result::make()->meta([
            'mode' => $stats['mode'],
            'archived' => $stats['archived'],
            'failed' => $stats['failed'],
            'last_archived' => $stats['last_archived']?->toIso8601String(),
        ]);

        if ($stats['mode'] === 'off') {
            $result->shortSummary('off');

            return $required ? $result->failed('WAL archiving is off: point-in-time recovery is not possible.') : $result->ok();
        }

        $lastArchived = $stats['last_archived'];
        $lastFailed = $stats['last_failed'];

        if ($lastFailed !== null && ($lastArchived === null || $lastFailed->greaterThan($lastArchived))) {
            return $result->shortSummary('failing')->failed("WAL archiving has failed since {$lastFailed->toIso8601String()}.");
        }

        if ($lastArchived === null) {
            return $result->shortSummary('nothing yet')->warning('No WAL has been archived yet.');
        }

        $minutes = (int) floor($lastArchived->diffInMinutes($now, true));
        $result->shortSummary("{$minutes} min ago");

        return $minutes >= $warnAfterMinutes
            ? $result->warning("No WAL was archived in the last {$minutes} minutes.")
            : $result->ok();
    }
}
