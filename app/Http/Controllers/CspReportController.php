<?php

namespace App\Http\Controllers;

use App\Support\Security\CspReport;
use App\Support\Site;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use JsonException;
use Throwable;

/**
 * Where each site's browsers send Content-Security-Policy violations
 * (ASVS V3.4; issue #838; Q235): POST /csp-reports/citizen and
 * /csp-reports/staff, named by SecurityHeaders in report-to and
 * report-uri. No session, CSRF token or cookie; a limiter per site.
 *
 * Each report becomes one "csp.violation" warning in the application log,
 * with only what CspReport keeps and the page as its route pattern
 * ("{locale}/letters/{code}"), so no code or query from the address is
 * logged. The IP address and the user agent are never read.
 */
final class CspReportController
{
    public const MAX_BYTES = 16 * 1024;

    private const TYPES = ['application/reports+json', 'application/csp-report', 'application/json'];

    public function __invoke(Request $request): Response
    {
        $type = strtolower(trim(explode(';', (string) $request->header('Content-Type'))[0]));
        if (! in_array($type, self::TYPES, true)) {
            return response()->noContent(415);
        }

        $body = $request->getContent();
        if (strlen($body) > self::MAX_BYTES) {
            return response()->noContent(413);
        }

        try {
            $payload = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return response()->noContent(400);
        }

        $site = Site::current()->value;
        foreach (CspReport::read($payload) as $report) {
            $path = $report['page_path'];
            unset($report['page_path']);

            Log::warning('csp.violation', ['site' => $site, 'page' => $path === null ? null : self::pattern($path)] + $report);
        }

        return response()->noContent();
    }

    /** The route pattern a path matches on this site, or "unknown". */
    private static function pattern(string $path): string
    {
        try {
            return '/'.ltrim(Route::getRoutes()->match(new Request(server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $path]))->uri(), '/');
        } catch (Throwable) {
            return 'unknown';
        }
    }
}
