<?php

/*
 * Ported from obssa/harari-ita-portal@9b1af658d063ceaf1f88be4afb55c678c845eb97:tests/Feature/Public/SecurityHeadersTest.php.
 * Changes (port-list.md part 4): both sites are tested; no external origin
 * may appear in either policy; the admin-path tests are replaced by site
 * tests; the media sandbox test uses a test route; Referrer-Policy is
 * no-referrer; CORP is checked.
 */

use App\Http\Middleware\SecurityHeaders;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Vite;

/**
 * Every source in a policy must be a keyword, the nonce or data:/blob:.
 * Which keywords each site may use is tested separately.
 * No host and no scheme that names another origin (threat model TM-1.5).
 */
function cspExternalSources(string $policy): array
{
    $allowed = '/^(\'(self|none|unsafe-eval|unsafe-inline)\'|\'nonce-[A-Za-z0-9]+\'|data:|blob:)$/';
    $found = [];

    foreach (explode(';', $policy) as $directive) {
        $parts = preg_split('/\s+/', trim($directive), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        // Where reports go is not a source; CspReportTest checks it is this site's own path.
        if (in_array($parts[0] ?? '', ['report-uri', 'report-to'], true)) {
            continue;
        }
        foreach (array_slice($parts, 1) as $source) {
            if (preg_match($allowed, $source) !== 1) {
                $found[] = $source;
            }
        }
    }

    return $found;
}

it('sends the citizen site a strict policy with a fresh nonce', function () {
    $first = $this->get('/am')->assertOk();
    $nonce = Vite::cspNonce();
    $policy = (string) $first->headers->get('Content-Security-Policy');

    expect($nonce)->toBeString()->not->toBeEmpty()
        ->and($policy)->toBe(SecurityHeaders::citizenPolicy((string) $nonce))
        ->toContain("script-src 'self' 'nonce-{$nonce}'")
        ->toContain("style-src 'self' 'nonce-{$nonce}'")
        ->toContain("object-src 'none'", "base-uri 'self'", "frame-ancestors 'none'", "form-action 'self'")
        ->not->toContain('unsafe-eval')
        ->not->toContain('unsafe-inline');

    $second = (string) $this->get('/am')->headers->get('Content-Security-Policy');
    expect($second)->not->toBe($policy);
});

it('sends the staff site the threat model §6.5 exception: eval for Alpine, but nonce-only scripts', function () {
    $this->bootAsSite('staff');

    $policy = (string) $this->get('/login')->assertOk()->headers->get('Content-Security-Policy');
    $nonce = (string) Vite::cspNonce();
    $scriptSrc = collect(explode(';', $policy))->map(fn (string $d) => trim($d))->first(fn (string $d) => str_starts_with($d, 'script-src '));

    expect($policy)->toBe(SecurityHeaders::staffPolicy($nonce))
        ->toContain("frame-ancestors 'none'", "object-src 'none'", "form-action 'self'")
        ->and($scriptSrc)->toBe("script-src 'self' 'nonce-{$nonce}' 'unsafe-eval'")
        ->not->toContain('unsafe-inline');
});

it('never allows eval or inline code on the citizen site', function () {
    expect(SecurityHeaders::citizenPolicy('abc123'))
        ->not->toContain('unsafe-eval')
        ->not->toContain('unsafe-inline');
});

it('allows no external origin in either policy', function (string $policy) {
    expect(cspExternalSources($policy))->toBe([]);
})->with([
    'citizen' => fn () => SecurityHeaders::citizenPolicy('abc123'),
    'staff' => fn () => SecurityHeaders::staffPolicy('abc123'),
]);

it('catches an external origin if one is added', function () {
    expect(cspExternalSources("script-src 'self' https://cdn.example.com; img-src *"))
        ->toBe(['https://cdn.example.com', '*']);
});

it('sends the other security headers on every response, on every site', function (string $site, string $path) {
    $this->bootAsSite($site);

    $response = $this->get($path);

    $response->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('Referrer-Policy', 'no-referrer')
        ->assertHeader('Cross-Origin-Opener-Policy', 'same-origin')
        ->assertHeader('Cross-Origin-Resource-Policy', 'same-origin');
    // The citizen site may record a voice note on its own pages (ADR-0038; issue #971); no other site may.
    expect($response->headers->get('Permissions-Policy'))->toContain('camera=()', $site === 'citizen' ? 'microphone=(self)' : 'microphone=()', 'geolocation=()')
        ->and($response->headers->get('Content-Security-Policy'))->toContain("frame-ancestors 'none'");
})->with(['citizen', 'staff', 'worker'])->with(['/', '/up', '/does-not-exist']);

it('lets the citizen site play back a recording before it is sent', function () {
    expect(SecurityHeaders::citizenPolicy('abc123'))->toContain("media-src 'self' blob:");
});

it('adds HSTS only over HTTPS', function () {
    expect($this->get('https://localhost/')->headers->get('Strict-Transport-Security'))
        ->toBe('max-age=31536000; includeSubDomains')
        ->and($this->get('http://localhost/')->headers->has('Strict-Transport-Security'))->toBeFalse();
});

it('keeps a policy that a controller sets, such as a sandbox for a preview', function () {
    Route::get('/test-sandboxed', fn () => response('x')->header('Content-Security-Policy', "sandbox; default-src 'none'"));

    expect($this->get('/test-sandboxed')->headers->get('Content-Security-Policy'))
        ->toBe("sandbox; default-src 'none'");
});
