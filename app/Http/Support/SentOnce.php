<?php

namespace App\Http\Support;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

/**
 * A form that must take effect once, however often it arrives (screen
 * A14 "retries never duplicate"; issue #930; Q270). The page carries a
 * random key; the first request with it runs, under a lock on the key in
 * the shared cache, so both citizen servers see it, and leaves its result,
 * encrypted, for a while. A repeat gets that result back instead of running
 * again: a grievance sent twice, because the first answer was lost on the
 * way, is filed once and the same receipt is shown.
 */
final class SentOnce
{
    public static function key(): string
    {
        return bin2hex(random_bytes(16));
    }

    /** @phpstan-assert-if-true string $key */
    public static function valid(mixed $key): bool
    {
        return is_string($key) && preg_match('/\A[0-9a-f]{32}\z/', $key) === 1;
    }

    /**
     * What the first request with this key left, if it has finished.
     *
     * @return array<string, mixed>|null
     */
    public static function earlier(string $scope, string $key): ?array
    {
        $sealed = Cache::get(self::name('done', $scope, $key));
        if (! is_string($sealed)) {
            return null;
        }
        $result = Crypt::decrypt($sealed);

        return is_array($result) ? $result : null;
    }

    /**
     * Runs $first once for this key. It returns what a repeat should get,
     * or null when nothing took effect (a repeat then runs again).
     *
     * @template T
     *
     * @param  int  $waitSeconds  how long a repeat waits for the first request to finish
     * @param  callable(): array{0: T, 1: array<string, mixed>|null}  $first  its answer, and what to keep
     * @param  callable(array<string, mixed>): T  $again  the answer to a repeat, from what was kept
     * @param  callable(): T  $busy  the answer when the first request is still running
     * @return T
     */
    public static function run(string $scope, string $key, int $keepSeconds, int $waitSeconds, callable $first, callable $again, callable $busy): mixed
    {
        $lock = Cache::lock(self::name('lock', $scope, $key), $waitSeconds * 3);
        try {
            $lock->block($waitSeconds);
        } catch (LockTimeoutException) {
            return $busy();
        }

        try {
            $earlier = self::earlier($scope, $key);
            if ($earlier !== null) {
                return $again($earlier);
            }

            [$answer, $keep] = $first();
            if ($keep !== null) {
                Cache::put(self::name('done', $scope, $key), Crypt::encrypt($keep), $keepSeconds);
            }

            return $answer;
        } finally {
            $lock->release();
        }
    }

    private static function name(string $kind, string $scope, string $key): string
    {
        return 'sent-once:'.$kind.':'.$scope.':'.hash('sha256', $key);
    }
}
