<?php

namespace App\Domain\Sla;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * A stretch of time when a clock does not run: awaiting the citizen, on
 * hold, or a declared shutdown (SLA design §2.2). A pause with no end is
 * still running.
 */
final readonly class Pause
{
    public function __construct(
        public CarbonImmutable $from,
        public ?CarbonImmutable $to = null,
    ) {
        if ($to !== null && $to->lessThan($from)) {
            throw new InvalidArgumentException('A pause cannot end before it starts.');
        }
    }
}
