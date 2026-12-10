<?php

namespace App\Domain\Evidence;

/**
 * An opened item. $isOriginal is true for a download: the file as the
 * filer sent it, which the staff site shows behind a warning (ADR-0011).
 */
final readonly class OpenedEvidence
{
    public function __construct(
        public string $filename,
        public string $mimeType,
        #[\SensitiveParameter] public string $bytes,
        public string $sha256,
        public bool $isOriginal,
    ) {}
}
