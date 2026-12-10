<?php

namespace App\Domain\Sla;

use Carbon\CarbonImmutable;

/**
 * A computed deadline. Both instants are in UTC and fall at 23:59:59 local
 * time (SLA design §2.1).
 */
final readonly class Deadline
{
    public function __construct(
        /** The deadline with no pauses: the allowed time, for SLA health. */
        public CarbonImmutable $base,
        /** The deadline with pauses added and rounded up to a whole local day. */
        public CarbonImmutable $due,
        /** Paused time counted, overlaps merged, in seconds. */
        public int $pausedSeconds,
    ) {}

    /**
     * The deadline to show: never earlier than one already shown, for
     * example after a holiday is deleted (SLA design §6).
     */
    public function notBefore(?CarbonImmutable $shown): CarbonImmutable
    {
        return $shown !== null && $shown->greaterThan($this->due) ? $shown : $this->due;
    }
}
