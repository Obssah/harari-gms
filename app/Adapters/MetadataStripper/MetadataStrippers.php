<?php

namespace App\Adapters\MetadataStripper;

use App\Domain\Evidence\SafeCopy;
use App\Ports\MetadataStripper;

/**
 * Asks each stripper in turn and keeps the first safe copy: images by
 * GD, DOCX and XLSX by their package, PDFs by qpdf (ADR-0011 step 4;
 * TM-6.2), sound by FFmpeg (ADR-0038).
 */
final readonly class MetadataStrippers implements MetadataStripper
{
    /** @var list<MetadataStripper> */
    private array $strippers;

    public function __construct(MetadataStripper ...$strippers)
    {
        $this->strippers = array_values($strippers);
    }

    public function safeCopy(#[\SensitiveParameter] string $bytes, string $mimeType): ?SafeCopy
    {
        foreach ($this->strippers as $stripper) {
            $copy = $stripper->safeCopy($bytes, $mimeType);
            if ($copy !== null) {
                return $copy;
            }
        }

        return null;
    }
}
