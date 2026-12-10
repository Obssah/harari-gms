<?php

/* Ported from obssa/harari-pp-portal@6af9413b6fc4ceeb35a81f5b16f3ee4ffe316f53:app/Domain/Health/Support/RecentErrors.php. Changes: namespace App\Support\Health; IPv4 and IPv6 addresses in a message are masked before it is returned (no IP addresses for citizens, ADR-0015). */

namespace App\Support\Health;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Str;
use Throwable;

/**
 * The newest errors in the application log (issue #102), for the health page
 * while no error tracker is set up. Reads only the end of the newest log
 * files and only the first line of each entry, without its context.
 */
final class RecentErrors
{
    private const PATTERN = '/^\[(\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2})[^\]]*\] [\w-]+\.(ERROR|CRITICAL|ALERT|EMERGENCY): (.*)$/';

    private const TAIL_BYTES = 512 * 1024;

    /**
     * @return list<array{at: CarbonImmutable, level: string, message: string}> newest first
     */
    public static function read(int $limit = 10, ?DateTimeInterface $since = null, ?string $directory = null): array
    {
        $files = glob(($directory ?? storage_path('logs')).'/laravel*.log') ?: [];
        usort($files, fn (string $a, string $b): int => (int) filemtime($b) <=> (int) filemtime($a));

        $entries = [];
        foreach (array_slice($files, 0, 3) as $file) {
            foreach (self::lines($file) as $line) {
                if (preg_match(self::PATTERN, $line, $m) !== 1) {
                    continue;
                }
                try {
                    $at = CarbonImmutable::parse($m[1], (string) config('app.timezone', 'UTC'));
                } catch (Throwable) {
                    continue;
                }
                if ($since !== null && $at->lessThan($since)) {
                    continue;
                }
                $entries[] = ['at' => $at, 'level' => $m[2], 'message' => Str::limit(self::maskAddresses(trim(Str::before($m[3], ' {"'))), 300)];
            }
        }

        usort($entries, fn (array $a, array $b): int => $b['at'] <=> $a['at']);

        return array_slice($entries, 0, $limit);
    }

    public static function countSince(DateTimeInterface $since, ?string $directory = null): int
    {
        return count(self::read(PHP_INT_MAX, $since, $directory));
    }

    /**
     * Replaces anything that looks like an IPv4 or IPv6 address with
     * "[address]": the log should hold none for citizens, and the health
     * page must not show one if it slipped in.
     */
    public static function maskAddresses(string $message): string
    {
        return (string) preg_replace_callback(
            '/(?<![\w.:])(?:[0-9A-Fa-f]{0,4}(?::[0-9A-Fa-f]{0,4}){2,7}(?:\.\d{1,3}){0,3}|\d{1,3}(?:\.\d{1,3}){3})(?![\w:]|\.\d)/',
            fn (array $m): string => filter_var($m[0], FILTER_VALIDATE_IP) !== false ? '[address]' : $m[0],
            $message,
        );
    }

    /**
     * @return list<string>
     */
    private static function lines(string $file): array
    {
        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            return [];
        }
        $size = (int) filesize($file);
        if ($size > self::TAIL_BYTES) {
            fseek($handle, $size - self::TAIL_BYTES);
            fgets($handle); // skip the partial first line
        }
        $text = (string) stream_get_contents($handle);
        fclose($handle);

        return preg_split('/\R/', $text) ?: [];
    }
}
