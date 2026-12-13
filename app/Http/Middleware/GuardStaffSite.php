<?php

namespace App\Http\Middleware;

use App\Support\Site;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The staff site's network guard on every request, not only on the
 * routes of its route file and panels (architecture.md §6;
 * staff-console-map.md §8 item 8; issue #582; Q179).
 *
 * Packages register routes of their own outside those groups: Livewire's
 * file upload and preview, Filament's export and import downloads, the
 * local disk's served files, and the health check at /up. As global
 * middleware this runs before routing, so each of them is refused to a
 * client outside the allowed ranges too. On any other site it does
 * nothing.
 */
final class GuardStaffSite
{
    public function __construct(private readonly RestrictStaffNetwork $guard) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (Site::current() !== Site::Staff) {
            return $next($request);
        }

        return $this->guard->handle($request, $next);
    }
}
