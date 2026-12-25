<?php

namespace App\Http\Middleware;

use App\Support\Database\HeldStaffContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps a staff member's RLS context open for the whole of a Livewire
 * update (issue #1151; HeldStaffContext). Livewire runs the page's
 * SetStaffContext before it calls the component; without this, the
 * component ran with no app.staff_id. Every other request passes through
 * untouched: the citizen site has no Livewire route at all.
 */
final class HoldStaffContextForLivewire
{
    public function __construct(private readonly HeldStaffContext $held) {}

    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();
        if (! $route instanceof Route || ! $route->named('*livewire.update')) {
            /** @var Response */
            return $next($request);
        }

        return $this->held->around(function () use ($next, $request): Response {
            /** @var Response */
            return $next($request);
        });
    }
}
