<?php

namespace App\Ports;

use App\Domain\Evidence\SafeCopy;

/**
 * Makes the safe copy of an image (ADR-0011 step 4): re-encoded, so it
 * carries no EXIF, GPS or other metadata that could unmask the filer.
 */
interface MetadataStripper
{
    /**
     * The safe copy, or null when this type has none (PDF, audio, video and
     * Office files until CDR in v1.1; images that cannot be decoded).
     */
    public function safeCopy(#[\SensitiveParameter] string $bytes, string $mimeType): ?SafeCopy;
}
