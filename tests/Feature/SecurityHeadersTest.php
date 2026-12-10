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
 * No host and no scheme that names another origin (threat model TM-1.5).
 */
function cspExternalSources(string $policy): array
{
    $allowed = '/^(\'(self|none)\'|\'nonce-[A-Za-z0-9]+\'|data:|blob:)$/';
    $found = [];

    foreach (explode(';', $policy) as $directive) {
        $parts = preg_split('/\s+/', trim($directive), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach (array_slice($parts, 1) as $source) {
            if (preg_match($allowed, $source) !== 1) {
                $found[] = $source;
            }
        }
    }

    return $found;
}

it('sends the citizen site a strict policy with a fresh nonce', function () {
    $first = $this->get('/')->assertOk();
    $nonce = Vite::cspNonce();
    $policy = (string) $first->headers->get('Content-Security-Policy');

    expect($nonce)->toBeString()->not->toBeEmpty()
        ->and($policy)->toBe(SecurityHeaders::citizenPolicy((string) $nonce))
        ->toContain("script-src 'self' 'nonce-{$nonce}'")
        ->toContain("style-src 'self' 'nonce-{$nonce}'")
        ->toContain("object-src 'none'", "base-uri 'self'", "frame-ancestors 'none'", "form-action 'self'")
        ->not->toContain('unsafe-eval')
        ->not->toContain('unsafe-inline');

    $second = (string) $this->get('/')->headers->get('Content-Security-Policy');
    expect($second)->not->toBe($policy);
});

it('sends the staff site its own policy, still without unsafe-eval or unsafe-inline', function () {
    $this->bootAsSite('staff');

    $policy = (string) $this->get('/')->assertOk()->headers->get('Content-Security-Policy');

    expect($policy)->toBe(SecurityHeaders::staffPolicy((string) Vite::cspNonce()))
        ->toContain("frame-ancestors 'none'", "object-src 'none'")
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
    expect(cspExternalSources("script-src 'self' https://challenges.cloudflare.com; img-src *"))
        ->toBe(['https://challenges.cloudflare.com', '*']);
});

it('sends the other security headers on every response, on every site', function (string $site, string $path) {
    $this->bootAsSite($site);

    $response = $this->get($path);

    $response->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('Referrer-Policy', 'no-referrer')
        ->assertHeader('Cross-Origin-Opener-Policy', 'same-origin')
        ->assertHeader('Cross-Origin-Resource-Policy', 'same-origin');
    expect($response->headers->get('Permissions-Policy'))->toContain('camera=()', 'microphone=()', 'geolocation=()')
        ->and($response->headers->get('Content-Security-Policy'))->toContain("frame-ancestors 'none'");
})->with(['citizen', 'staff', 'worker'])->with(['/', '/up', '/does-not-exist']);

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
