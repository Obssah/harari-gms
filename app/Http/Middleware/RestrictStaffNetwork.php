<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * The staff site's second network guard (architecture.md §6, step 4).
 *
 * The main control is the edge allow-list behind the staff VPN. This guard
 * catches a mis-set edge rule or a proxy bypassed inside the staff zone: the
 * client address, as forwarded by the trusted edge proxy only
 * (config/trustedproxy.php), must be in config('gms.staff_networks').
 * With no ranges configured, every request is refused (fail closed).
 *
 * The address is compared and dropped. It is never stored or logged here;
 * staff sign-in events record it in the audit log (ADR-0023).
 *
 * Rewritten, not ported: replaces the portals' RestrictAdminByIp, which
 * trusted Cloudflare's forwarded headers (port-list.md part 4). Registered
 * only for the staff site's routes; it never runs on the citizen site.
 */
final class RestrictStaffNetwork
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var list<string> $ranges */
        $ranges = config('gms.staff_networks', []);
        $address = $request->ip();

        if ($ranges === [] || $address === null || ! IpUtils::checkIp($address, $ranges)) {
            abort(Response::HTTP_FORBIDDEN);
        }

        return $next($request);
    }
}
