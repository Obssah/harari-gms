<?php

namespace App\Http\Middleware;

use App\Support\Database\HeldStaffContext;
use App\Support\Database\StaffContext;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs an authenticated staff request in a transaction with app.staff_id
 * set from the signed-in user (architecture.md §4.2). Placed after
 * Authenticate in the staff panel, Livewire requests included.
 *
 * On a Livewire update this runs before Livewire calls the component, so
 * wrapping would end the transaction too early: there the context is
 * opened and held to the end of the update instead (HeldStaffContext;
 * issue #1151).
 */
final class SetStaffContext
{
    public function __construct(private readonly HeldStaffContext $held) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = Filament::auth()->user();

        if ($user === null) {
            abort(Response::HTTP_UNAUTHORIZED);
        }

        $staffId = (string) $user->getAuthIdentifier();

        if ($this->held->begin($staffId)) {
            /** @var Response */
            return $next($request);
        }

        /** @var Response */
        return StaffContext::run($staffId, fn () => $next($request));
    }
}
