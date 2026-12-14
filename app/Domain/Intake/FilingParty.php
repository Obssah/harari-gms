<?php

namespace App\Domain\Intake;

use InvalidArgumentException;

/**
 * Whom a filing is about (screen A09; ADR-0035): an office, and either one
 * official an administrator lists for it or none ("I don't know the
 * name"), with an optional hint of up to 300 characters for the latter.
 * The database checks the office and the official at T1 and records the
 * case's first party in the same transaction.
 */
final readonly class FilingParty
{
    public const HINT_MAX = 300;

    public ?string $hint;

    public function __construct(
        public string $officeId,
        public ?string $officialId = null,
        ?string $hint = null,
    ) {
        $hint = $hint === null ? null : trim($hint);
        $this->hint = $hint === '' ? null : $hint;
        if ($this->hint !== null && $officialId !== null) {
            throw new InvalidArgumentException('A hint is only for an official the filer cannot name.');
        }
        if ($this->hint !== null && mb_strlen($this->hint) > self::HINT_MAX) {
            throw new InvalidArgumentException('The hint must be at most '.self::HINT_MAX.' characters.');
        }
    }

    /** @return array{office_id: string, official_id?: string, hint?: string} */
    public function toPayload(): array
    {
        return array_filter([
            'office_id' => $this->officeId,
            'official_id' => $this->officialId,
            'hint' => $this->hint,
        ], fn (?string $v): bool => $v !== null);
    }
}
