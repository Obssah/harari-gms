<?php

namespace App\Audit;

/**
 * The result of a check of the chain (data-model.md §8, D17): the nightly
 * job or a check on demand. $checkId is its row in audit.chain_checks.
 */
final readonly class ChainStatus
{
    /**
     * @param  list<string>  $anchorProblems  one line per anchor that no longer holds
     */
    public function __construct(
        public int $checked,
        public ?int $firstBadId,
        public ?string $problem,
        public int $anchors,
        public array $anchorProblems,
        public ?int $checkId = null,
    ) {}

    public function isSound(): bool
    {
        return $this->problem === null && $this->anchorProblems === [];
    }
}
