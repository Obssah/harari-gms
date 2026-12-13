<?php

use App\Http\Controllers\CspReportController;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;

/*
| CSP violation reports to each site's own endpoint (ASVS V3.4; issue #838;
| Q235). Synthetic reports only; no real browser data.
*/

/** POSTs $body to $path as $type, as a browser's Reporting API does. */
function cvrPost(string $path, string $body, string $type = 'application/reports+json'): TestResponse
{
    return test()->call('POST', $path, [], [], [], ['CONTENT_TYPE' => $type], $body);
}

/** @return array<string, mixed> one Reporting API csp-violation report */
function cvrReport(array $body = []): array
{
    return [
        'type' => 'csp-violation',
        'age' => 10,
        'url' => 'https://localhost/am/letters/ABCD1234EFGH?ref=x',
        'user_agent' => 'Synthetic browser 1.0',
        'body' => $body + [
            'documentURL' => 'https://localhost/am/letters/ABCD1234EFGH?ref=x',
            'blockedURL' => 'https://other.example/x.js?token=synthetic',
            'effectiveDirective' => 'script-src-elem',
            'originalPolicy' => "default-src 'self'",
            'sourceFile' => 'https://localhost/build/app.js?v=1',
            'sample' => 'synthetic sample with a receipt code',
            'disposition' => 'enforce',
            'statusCode' => 200,
            'lineNumber' => 12,
            'columnNumber' => 4,
        ],
    ];
}

/** @return list<array<string, mixed>> the context of each csp.violation warning logged */
function cvrLogged(): array
{
    $logged = [];
    Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context) use (&$logged): bool {
        if ($message === 'csp.violation') {
            $logged[] = $context;
        }

        return true;
    });

    return $logged;
}

it('names each site\'s own report endpoint in its policy, and nowhere else', function (string $site, string $path) {
    $this->bootAsSite($site);

    $response = $this->get($site === 'staff' ? '/login' : '/am');
    $policy = (string) $response->headers->get('Content-Security-Policy');

    expect($policy)->toContain("report-uri {$path}", 'report-to csp')
        ->and($response->headers->get('Reporting-Endpoints'))->toBe("csp=\"{$path}\"")
        ->and(str_starts_with($path, '/'))->toBeTrue();
})->with([
    'citizen' => ['citizen', SecurityHeaders::CITIZEN_REPORTS],
    'staff' => ['staff', SecurityHeaders::STAFF_REPORTS],
]);

it('logs a Reporting API report with the route pattern and origins only, and sets no cookie', function () {
    Log::spy();

    $response = cvrPost(SecurityHeaders::CITIZEN_REPORTS, json_encode([cvrReport(), ['type' => 'deprecation', 'body' => []]], JSON_THROW_ON_ERROR));

    $response->assertNoContent();
    expect($response->headers->getCookies())->toBe([])
        ->and(cvrLogged())->toBe([[
            'site' => 'citizen',
            'page' => '/{locale}/letters/{code}',
            'directive' => 'script-src-elem',
            'blocked' => 'https://other.example',
            'source' => 'https://localhost',
            'line' => 12,
            'disposition' => 'enforce',
        ]]);
});

it('logs an older report-uri report on the staff site, keeping only the directive\'s name', function () {
    $this->bootAsSite('staff');
    Log::spy();

    $body = json_encode(['csp-report' => [
        'document-uri' => 'https://localhost/admin?tab=x',
        'violated-directive' => "style-src 'self'",
        'blocked-uri' => 'inline',
        'disposition' => 'report',
        'script-sample' => 'synthetic sample',
    ]], JSON_THROW_ON_ERROR);

    cvrPost(SecurityHeaders::STAFF_REPORTS, $body, 'application/csp-report')->assertNoContent();

    expect(cvrLogged())->toBe([[
        'site' => 'staff',
        'page' => '/admin',
        'directive' => 'style-src',
        'blocked' => 'inline',
        'source' => null,
        'line' => null,
        'disposition' => 'report',
    ]]);
});

it('keeps nothing it cannot name: an unknown page, a path or query as blocked, a bad directive', function () {
    Log::spy();

    cvrPost(SecurityHeaders::CITIZEN_REPORTS, json_encode([cvrReport([
        'documentURL' => 'https://localhost/no-such-page/ABCD1234EFGH',
        'blockedURL' => 'javascript:alert(1)',
        'effectiveDirective' => 'Script-Src; DROP',
        'sourceFile' => 'chrome-extension://synthetic/x.js',
        'lineNumber' => -3,
    ])], JSON_THROW_ON_ERROR))->assertNoContent();

    expect(cvrLogged())->toBe([[
        'site' => 'citizen',
        'page' => 'unknown',
        'directive' => 'unknown',
        'blocked' => 'other',
        'source' => null,
        'line' => null,
        'disposition' => 'enforce',
    ]]);
});

it('logs at most 20 reports from one request', function () {
    Log::spy();

    cvrPost(SecurityHeaders::CITIZEN_REPORTS, json_encode(array_fill(0, 25, cvrReport()), JSON_THROW_ON_ERROR))->assertNoContent();

    expect(cvrLogged())->toHaveCount(20);
});

it('refuses another content type, a body that is too large, and broken JSON, and logs nothing', function (string $body, string $type, int $status) {
    Log::spy();

    cvrPost(SecurityHeaders::CITIZEN_REPORTS, $body, $type)->assertStatus($status);

    Log::shouldNotHaveReceived('warning');
})->with([
    'form data' => ['a=b', 'application/x-www-form-urlencoded', 415],
    'too large' => [fn () => json_encode([cvrReport(['sample' => str_repeat('x', CspReportController::MAX_BYTES)])], JSON_THROW_ON_ERROR), 'application/reports+json', 413],
    'broken JSON' => ['[{"type":', 'application/reports+json', 400],
    'not a report' => ['{"hello":"world"}', 'application/json', 204],
]);

it('stops a flood of reports with 429', function () {
    config(['gms.rate_limits.csp_reports_per_minute' => 2]);
    Log::spy();
    $body = json_encode([cvrReport()], JSON_THROW_ON_ERROR);

    $statuses = array_map(fn (): int => cvrPost(SecurityHeaders::CITIZEN_REPORTS, $body)->getStatusCode(), range(1, 3));

    expect($statuses)->toBe([204, 204, 429])
        ->and(cvrLogged())->toHaveCount(2);
});

it('answers only POST', function () {
    $this->get(SecurityHeaders::CITIZEN_REPORTS)->assertStatus(405);
});
