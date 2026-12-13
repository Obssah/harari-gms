<?php

namespace App\Support\Security;

/**
 * Reads the CSP violation reports a browser sends to /csp-reports/{site}
 * (ASVS V3.4; issue #838) and keeps only what a reviewer needs to see
 * what was blocked and where (threat model §6.5).
 *
 * Both formats are read: the Reporting API's list of reports
 * (application/reports+json, type "csp-violation") and the older
 * report-uri object (application/csp-report, {"csp-report": {...}}).
 *
 * Kept: the directive, what was blocked (its origin, or a keyword such as
 * "inline"; never a path or query), the page's path (the caller turns it
 * into the route pattern), the script's origin and line, and enforce or
 * report. Never kept: the sample, the full blocked URL, the referrer, the
 * status code. The request's IP address and user agent are not read here.
 */
final class CspReport
{
    public const MAX_REPORTS = 20;

    private const KEYWORDS = ['inline', 'eval', 'wasm-eval', 'data', 'blob', 'self', 'trusted-types-policy', 'trusted-types-sink'];

    /**
     * @return list<array{directive: string, blocked: string, page_path: string|null, source: string|null, line: int|null, disposition: string}>
     */
    public static function read(mixed $payload): array
    {
        if (! is_array($payload)) {
            return [];
        }

        $bodies = [];

        if (array_is_list($payload)) {
            foreach ($payload as $report) {
                if (is_array($report) && ($report['type'] ?? null) === 'csp-violation' && is_array($report['body'] ?? null)) {
                    $bodies[] = self::fromReportingApi($report['body']);
                }
            }
        } elseif (is_array($payload['csp-report'] ?? null)) {
            $bodies[] = self::fromReportUri($payload['csp-report']);
        }

        return array_slice($bodies, 0, self::MAX_REPORTS);
    }

    /**
     * @param  array<mixed>  $body
     * @return array{directive: string, blocked: string, page_path: string|null, source: string|null, line: int|null, disposition: string}
     */
    private static function fromReportingApi(array $body): array
    {
        return self::keep(
            $body['effectiveDirective'] ?? null,
            $body['blockedURL'] ?? null,
            $body['documentURL'] ?? null,
            $body['sourceFile'] ?? null,
            $body['lineNumber'] ?? null,
            $body['disposition'] ?? null,
        );
    }

    /**
     * @param  array<mixed>  $body
     * @return array{directive: string, blocked: string, page_path: string|null, source: string|null, line: int|null, disposition: string}
     */
    private static function fromReportUri(array $body): array
    {
        return self::keep(
            $body['effective-directive'] ?? $body['violated-directive'] ?? null,
            $body['blocked-uri'] ?? null,
            $body['document-uri'] ?? null,
            $body['source-file'] ?? null,
            $body['line-number'] ?? null,
            $body['disposition'] ?? null,
        );
    }

    /**
     * @return array{directive: string, blocked: string, page_path: string|null, source: string|null, line: int|null, disposition: string}
     */
    private static function keep(mixed $directive, mixed $blocked, mixed $document, mixed $source, mixed $line, mixed $disposition): array
    {
        // A violated-directive may carry its sources ("script-src 'self'"): the name is enough.
        $name = is_string($directive) ? strtolower(explode(' ', trim($directive))[0]) : '';

        return [
            'directive' => preg_match('/^[a-z][a-z-]{0,39}$/', $name) === 1 ? $name : 'unknown',
            'blocked' => self::blocked($blocked),
            'page_path' => self::path($document),
            'source' => is_string($source) ? self::origin($source) : null,
            'line' => is_int($line) && $line >= 0 && $line < 10_000_000 ? $line : null,
            'disposition' => $disposition === 'report' ? 'report' : 'enforce',
        ];
    }

    private static function blocked(mixed $value): string
    {
        if (! is_string($value) || $value === '') {
            return 'unknown';
        }

        $keyword = strtolower(rtrim($value, ':'));
        if (in_array($keyword, self::KEYWORDS, true)) {
            return $keyword;
        }

        return self::origin($value) ?? 'other';
    }

    /** scheme://host[:port] of an http(s) or ws(s) URL, or null. */
    private static function origin(string $url): ?string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);
        if (! in_array($scheme, ['http', 'https', 'ws', 'wss'], true) || preg_match('/^[a-z0-9.\-\[\]:]{1,253}$/', $host) !== 1) {
            return null;
        }

        return $scheme.'://'.$host.(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    /** The path of a page's URL, without its query or fragment, or null. */
    private static function path(mixed $url): ?string
    {
        if (! is_string($url)) {
            return null;
        }

        $path = parse_url($url, PHP_URL_PATH);

        return is_string($path) && str_starts_with($path, '/') && strlen($path) <= 2048 ? $path : null;
    }
}
