<?php

namespace App\Domain\Evidence;

enum StorageArea: string
{
    /** Uploaded, not yet scanned, or failed the scan. Never served. */
    case Quarantine = 'quarantine';

    /** Passed the scan. */
    case Evidence = 'evidence';
}
