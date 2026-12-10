<?php

namespace App\Audit;

use RuntimeException;

/**
 * The audit chain does not verify. This is an incident (threat-model.md
 * §6.4 and §9): nothing is anchored over a broken chain.
 */
final class AuditChainBroken extends RuntimeException
{
    public function __construct(public readonly ?int $firstBadId, public readonly string $problem)
    {
        parent::__construct("The audit chain is broken at event {$firstBadId}: {$problem}.");
    }
}
