<?php

/* Ported from obssa/harari-pp-portal@6af9413b6fc4ceeb35a81f5b16f3ee4ffe316f53:app/Domain/Health/Checks/StorageSizeCheck.php. Changes: namespace App\Support\Health\Checks; the quota comes from GMS_STORAGE_QUOTA_MB. */

namespace App\Support\Health\Checks;

use Spatie\Health\Checks\Check;
use Spatie\Health\Checks\Result;
use Symfony\Component\Finder\Finder;

/**
 * How much the given folders take (issue #102), against a quota when one is
 * set (`GMS_STORAGE_QUOTA_MB`). The disk check covers the server's free
 * space; this one says which part of it the application's own files use.
 */
final class StorageSizeCheck extends Check
{
    /** @var list<string> */
    private array $paths = [];

    private ?int $quotaMb = null;

    /**
     * @param  list<string>  $paths
     */
    public function paths(array $paths): self
    {
        $this->paths = $paths;

        return $this;
    }

    public function quotaMb(?int $megabytes): self
    {
        $this->quotaMb = $megabytes !== null && $megabytes > 0 ? $megabytes : null;

        return $this;
    }

    public function run(): Result
    {
        $megabytes = (int) round($this->bytes() / 1024 / 1024);
        $result = Result::make()->meta(['used_mb' => $megabytes, 'quota_mb' => $this->quotaMb]);

        if ($this->quotaMb === null) {
            return $result->shortSummary("{$megabytes} MB")->ok();
        }

        $percent = (int) round($megabytes / $this->quotaMb * 100);
        $result->shortSummary("{$megabytes} / {$this->quotaMb} MB ({$percent}%)");

        return match (true) {
            $percent >= 95 => $result->failed("Storage is {$percent}% of the quota."),
            $percent >= 80 => $result->warning("Storage is {$percent}% of the quota."),
            default => $result->ok(),
        };
    }

    private function bytes(): int
    {
        $existing = array_values(array_filter($this->paths, 'is_dir'));
        if ($existing === []) {
            return 0;
        }

        $bytes = 0;
        foreach (Finder::create()->files()->in($existing)->ignoreDotFiles(false) as $file) {
            $bytes += (int) $file->getSize();
        }

        return $bytes;
    }
}
