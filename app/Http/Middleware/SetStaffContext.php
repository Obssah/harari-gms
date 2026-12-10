<?php

namespace App\Http\Middleware;

use App\Support\Database\StaffContext;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs an authenticated staff request in a transaction with app.staff_id
 * set from the signed-in user (architecture.md §4.2). Placed after
 * Authenticate in the staff panel, Livewire requests included.
 */
final class SetStaffContext
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = Filament::auth()->user();

        if ($user === null) {
            abort(Response::HTTP_UNAUTHORIZED);
        }

        /** @var Response */
        return StaffContext::run((string) $user->getAuthIdentifier(), fn () => $next($request));
    }
}
