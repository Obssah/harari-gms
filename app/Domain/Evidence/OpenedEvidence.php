<?php

namespace App\Domain\Evidence;

final readonly class OpenedEvidence
{
    public function __construct(
        public string $filename,
        public string $mimeType,
        #[\SensitiveParameter] public string $bytes,
        public string $sha256,
    ) {}
}
