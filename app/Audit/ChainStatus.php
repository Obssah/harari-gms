<?php

namespace App\Audit;

/**
 * The result of the nightly check (data-model.md §8, D17).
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
    ) {}

    public function isSound(): bool
    {
        return $this->problem === null && $this->anchorProblems === [];
    }
}
