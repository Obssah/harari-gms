<?php

namespace App\Domain\Evidence;

final readonly class SafeCopy
{
    /**
     * @param  float|null  $seconds  how long the copy plays, for audio (ADR-0038); null for every other type
     */
    public function __construct(
        #[\SensitiveParameter] public string $bytes,
        public string $mimeType,
        public ?float $seconds = null,
    ) {}
}
