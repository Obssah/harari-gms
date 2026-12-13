<?php

namespace App\Support\Resilience;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * A circuit breaker for a service outside the GMS (ASVS V16.5.2; issue
 * #840; Q236). After $failures failures in a row the service is not asked
 * for $seconds: callers get an answer at once instead of waiting on a
 * timeout each. Then one call, and only one, may try again: a success
 * closes the breaker, a failure opens it for another $seconds.
 *
 * Only the caller decides what a failure is: no answer, or the service's
 * own error. A refusal that a visitor can cause (a wrong code) is not a
 * failure, or anyone could keep the service shut for everyone.
 *
 * The state is in the cache (Valkey), so every worker of the site shares
 * it. A cache that has lost it simply starts closed.
 */
final class CircuitBreaker
{
    public function __construct(
        private readonly string $name,
        private readonly int $failures,
        private readonly int $seconds,
    ) {}

    /** Whether the service may be asked now. */
    public function allows(): bool
    {
        $until = Cache::get($this->key('open_until'));
        if (! is_int($until)) {
            return true;
        }
        if (now()->getTimestamp() < $until) {
            return false;
        }

        // Half open: the first caller after the pause tries; the others wait for its answer.
        return Cache::add($this->key('trial'), true, $this->seconds);
    }

    public function succeeded(): void
    {
        if (Cache::get($this->key('open_until')) !== null) {
            Log::info('circuit.closed', ['breaker' => $this->name]);
        }

        Cache::forget($this->key('open_until'));
        Cache::forget($this->key('trial'));
        Cache::forget($this->key('failures'));
    }

    public function failed(): void
    {
        Cache::add($this->key('failures'), 0, 3600);
        $count = (int) Cache::increment($this->key('failures'));
        if ($count < max(1, $this->failures)) {
            return;
        }

        Cache::put($this->key('open_until'), now()->getTimestamp() + $this->seconds, 3600);
        Cache::forget($this->key('trial'));
        Log::warning('circuit.opened', ['breaker' => $this->name, 'failures' => $count, 'seconds' => $this->seconds]);
    }

    private function key(string $part): string
    {
        return 'breaker:'.$this->name.':'.$part;
    }
}
