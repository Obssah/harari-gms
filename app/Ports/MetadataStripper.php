<?php

namespace App\Ports;

use App\Domain\Evidence\SafeCopy;
use App\Domain\Evidence\ScannerUnavailable;

/**
 * Makes the safe copy of an image (ADR-0011 step 4): re-encoded, so it
 * carries no EXIF, GPS or other metadata that could unmask the filer.
 */
interface MetadataStripper
{
    /**
     * The safe copy, or null when this type has none (video until CDR in
     * v1.1; images that cannot be decoded; Office files, PDFs and sound
     * that cannot be read).
     *
     * @throws ScannerUnavailable when the tool a copy needs does not run, so the item stays pending
     */
    public function safeCopy(#[\SensitiveParameter] string $bytes, string $mimeType): ?SafeCopy;
}
