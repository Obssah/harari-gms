<?php

namespace App\Domain\Evidence;

final readonly class ScanVerdict
{
    private function __construct(public bool $clean, public ?string $finding) {}

    public static function clean(): self
    {
        return new self(true, null);
    }

    /**
     * @param  string  $finding  what the scanner found, e.g. a signature name
     */
    public static function infected(string $finding): self
    {
        $finding = trim((string) preg_replace('/[^\x20-\x7E]/', '', $finding));

        return new self(false, substr($finding === '' ? 'unnamed' : $finding, 0, 200));
    }
}
