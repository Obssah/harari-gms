<?php

namespace App\Http\Controllers\Citizen;

use App\Actions\Citizen\AccountSessions;
use Illuminate\Http\Request;

/**
 * The citizen's account sign-in held in this session (screens A05, A25;
 * issue #884; Q147, Q257): the session token from the phone code, kept
 * in the server-side session only, never in the page or a cookie of its
 * own. Checked against the database on every use, so a sign-in ended
 * elsewhere ends here too.
 */
final class SignedInAccount
{
    /** The session key that holds the token and when it ends. */
    public const SESSION = 'citizen_account';

    /** The token while the sign-in lasts, or null, forgetting an ended one. */
    public static function token(Request $request, AccountSessions $sessions): ?string
    {
        /** @var array{token?: string, expires_at?: int}|null $held */
        $held = $request->session()->get(self::SESSION);
        $token = $held['token'] ?? null;
        if ($token === null || ($held['expires_at'] ?? 0) <= now()->getTimestamp() || $sessions->check($token) === null) {
            $request->session()->forget(self::SESSION);

            return null;
        }

        return $token;
    }
}
