<?php

/*
 * Ported from obssa/harari-ita-portal@9b1af658d063ceaf1f88be4afb55c678c845eb97:app/Http/Middleware/SecurityHeaders.php.
 * Changes (port-list.md part 4, threat model §6.5, ASVS mapping V3.4):
 * - Every third-party origin removed (Cloudflare Turnstile, Facebook,
 *   YouTube, OpenStreetMap). Both policies allow only 'self' and the nonce.
 * - The policy is chosen by site (GMS_SITE, ADR-0020), not by an admin path.
 * - The staff policy no longer allows 'unsafe-inline' or 'unsafe-eval'.
 *   Filament arrives with #47, which applies the threat model §6.5 rule.
 * - Inline style attributes are no longer allowed on the citizen site.
 * - frame-src 'none': the GMS embeds no frames.
 * - Referrer-Policy is no-referrer (ASVS mapping V3.4).
 * - Cross-Origin-Resource-Policy: same-origin added.
 * - Violations are reported to the site's own endpoint (issue #838).
 */

namespace App\Http\Middleware;

use App\Support\Site;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Security headers on every response, on every site.
 *
 * The citizen site gets a strict Content-Security-Policy: scripts and
 * styles only from this site or with the per-request nonce. Views read the
 * nonce with Vite::cspNonce(). The staff site gets its own policy, because
 * it is a separate host with its own needs (ADR-0020). A policy set by a
 * controller, such as a sandbox for an evidence preview, is kept.
 *
 * Each policy sends its violations to the site's own endpoint, never to
 * another origin (ASVS V3.4; issue #838): report-to names the
 * Reporting-Endpoints entry "csp", and report-uri the same path for
 * browsers without the Reporting API. CspReportController logs them.
 */
final class SecurityHeaders
{
    /** Where the citizen site's browsers report CSP violations. */
    public const CITIZEN_REPORTS = '/csp-reports/citizen';

    /** Where the staff site's browsers report CSP violations. */
    public const STAFF_REPORTS = '/csp-reports/staff';

    public function handle(Request $request, Closure $next): Response
    {
        $nonce = Str::random(32);
        Vite::useCspNonce($nonce);

        /** @var Response $response */
        $response = $next($request);
        $headers = $response->headers;

        if (! $headers->has('Content-Security-Policy')) {
            $staff = Site::current() === Site::Staff;
            $headers->set('Content-Security-Policy', $staff ? self::staffPolicy($nonce) : self::citizenPolicy($nonce));
            $headers->set('Reporting-Endpoints', 'csp="'.($staff ? self::STAFF_REPORTS : self::CITIZEN_REPORTS).'"');
        }

        $headers->set('X-Content-Type-Options', 'nosniff');
        if (! $headers->has('X-Frame-Options')) {
            $headers->set('X-Frame-Options', 'DENY');
        }
        $headers->set('Referrer-Policy', 'no-referrer');
        // The citizen site records voice notes on its own pages (ADR-0038; issue #971); no other site uses the microphone.
        $microphone = Site::current() === Site::Citizen ? 'microphone=(self)' : 'microphone=()';
        $headers->set('Permissions-Policy', "camera=(), {$microphone}, geolocation=(), payment=(), usb=(), browsing-topics=()");
        $headers->set('Cross-Origin-Opener-Policy', 'same-origin');
        $headers->set('Cross-Origin-Resource-Policy', 'same-origin');

        if ($request->isSecure()) {
            $headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        return $response;
    }

    /**
     * Citizen site and /api/v1 (threat model §6.5): nonces, 'self' only,
     * no 'unsafe-eval', no 'unsafe-inline'.
     */
    public static function citizenPolicy(string $nonce): string
    {
        return implode('; ', [
            "default-src 'self'",
            "script-src 'self' 'nonce-{$nonce}'",
            "style-src 'self' 'nonce-{$nonce}'",
            "img-src 'self' data: blob:",
            "font-src 'self'",
            "connect-src 'self'",
            // A voice note is played back before it is sent (ADR-0038).
            "media-src 'self' blob:",
            "frame-src 'none'",
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'none'",
            'upgrade-insecure-requests',
            'report-uri '.self::CITIZEN_REPORTS,
            'report-to csp',
        ]);
    }

    /**
     * Staff site (threat model §6.5, rule 2). Filament 5 does not work with
     * Livewire's CSP-safe Alpine build (verified with Filament 5.12.5 and
     * Livewire 4.4.12: its templates call JSON.parse in Alpine expressions,
     * which the CSP build cannot evaluate, and sign-in stops at the TOTP
     * step). So, on the staff host only:
     * - 'unsafe-eval' for Alpine, but every script still needs the nonce
     *   (no 'unsafe-inline' for scripts) and comes from this host;
     * - inline styles, which Filament sets as style attributes and in
     *   <style> elements without a nonce. A nonce here would make browsers
     *   ignore 'unsafe-inline', so style-src has none.
     * The host is reachable only through the staff VPN (architecture.md §6).
     */
    public static function staffPolicy(string $nonce): string
    {
        return implode('; ', [
            "default-src 'self'",
            "script-src 'self' 'nonce-{$nonce}' 'unsafe-eval'",
            "style-src 'self' 'unsafe-inline'",
            "img-src 'self' data: blob:",
            "font-src 'self'",
            "connect-src 'self'",
            "media-src 'self' blob:",
            "frame-src 'none'",
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'none'",
            'upgrade-insecure-requests',
            'report-uri '.self::STAFF_REPORTS,
            'report-to csp',
        ]);
    }
}
