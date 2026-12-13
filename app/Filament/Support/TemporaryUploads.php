<?php

namespace App\Filament\Support;

use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * A file a member of staff uploads in a dialog waits in a Livewire
 * temporary file until the action seals it (ADR-0028, Q175). These take
 * the one real upload from a field that stores nothing, and delete it with
 * the meta file beside it, which holds the name it was sent with.
 */
final class TemporaryUploads
{
    /** The one file a FileUpload that stores nothing holds; a path typed by the browser is never one. */
    public static function one(mixed $state): ?TemporaryUploadedFile
    {
        if (is_array($state)) {
            $state = count($state) === 1 ? reset($state) : null;
        }

        return $state instanceof TemporaryUploadedFile ? $state : null;
    }

    /** Deletes a temporary upload and its meta file. */
    public static function discard(TemporaryUploadedFile $file): void
    {
        $file->delete();
        FileUploadConfiguration::storage()->delete(FileUploadConfiguration::path($file->getFilename().'.json', false));
    }
}
