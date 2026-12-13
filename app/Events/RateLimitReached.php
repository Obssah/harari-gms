<?php

namespace App\Events;

/**
 * A request was refused because a rate limit was reached (ASVS V16.3.3;
 * Q233). On the citizen site it names only the limiter and the route,
 * never the client: the citizen site does not see the client's address
 * (architecture.md §4.1 rule 8). On the staff site it also names the staff
 * member and their IP, as every staff event may (ADR-0023).
 */
final readonly class RateLimitReached
{
    public function __construct(
        public string $limiter,
        public ?string $route = null,
        public ?string $staffId = null,
        public ?string $sourceIp = null,
    ) {}
}
