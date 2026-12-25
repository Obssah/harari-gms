<?php

namespace App\Http\Middleware;

use App\Actions\Citizen\AccountSessions;
use App\Http\Controllers\Citizen\SignedInAccount;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tells the citizen layout whether this visitor is signed in to an
 * account, so its header offers "My grievances" and "Sign out" in place
 * of "Sign in" and "Create account" (issue #1143; ADR-0046).
 *
 * Only on the pages that are never stored (NoStore): a page the offline
 * worker or a cache may keep shows the same header to everyone, and so
 * says nothing about who was signed in. The answer lives in this request
 * only; it is not shared between requests.
 */
final class SignedInHeader
{
    /** The request attribute the layout reads. */
    public const ATTRIBUTE = 'citizen_signed_in';

    public function __construct(private readonly AccountSessions $sessions) {}

    public function handle(Request $request, Closure $next): Response
    {
        // Only a page shows a header, and only a visit with a session can be signed in.
        if ($request->isMethod('GET') && $request->hasSession()) {
            $request->attributes->set(self::ATTRIBUTE, SignedInAccount::token($request, $this->sessions) !== null);
        }

        return $next($request);
    }
}
