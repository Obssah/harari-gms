<?php

namespace App\Domain\Evidence;

final readonly class SafeCopy
{
    public function __construct(
        #[\SensitiveParameter] public string $bytes,
        public string $mimeType,
    ) {}
}
