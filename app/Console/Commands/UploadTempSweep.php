<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use League\Flysystem\FilesystemException;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;

/**
 * Every minute, from cron on each staff-web VM (ADR-0028, Q175): deletes
 * the Livewire temporary uploads older than 15 minutes, which a dialog
 * closed without saving left behind. A file that is used is deleted by its
 * action as soon as it is sealed. Not on the scheduler: each VM keeps its
 * own files.
 */
final class UploadTempSweep extends Command
{
    /** Minutes a temporary upload may wait (Q175). */
    public const MAX_AGE_MINUTES = 15;

    protected $signature = 'gms:upload-temp-sweep';

    protected $description = 'Delete the staff site\'s temporary uploads older than 15 minutes.';

    public function handle(): int
    {
        $disk = FileUploadConfiguration::storage();
        $cutoff = now()->subMinutes(self::MAX_AGE_MINUTES)->getTimestamp();
        $deleted = 0;

        foreach ($disk->allFiles(FileUploadConfiguration::directory()) as $path) {
            try {
                if ($disk->lastModified($path) < $cutoff && $disk->delete($path)) {
                    $deleted++;
                }
            } catch (FilesystemException) {
                // Gone already: its action or Livewire deleted it meanwhile.
            }
        }

        $this->info("Deleted {$deleted} temporary uploads older than ".self::MAX_AGE_MINUTES.' minutes.');

        return self::SUCCESS;
    }
}
