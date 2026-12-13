<?php

namespace App\Http\Controllers\Citizen;

use Illuminate\Http\Request;

/**
 * The receipt opened in this session (issue #846; Q238): the case proofs
 * while they last, nothing once they end.
 */
final class TrackedSession
{
    /**
     * The proofs, by case id, while they have not ended.
     *
     * @return array<string, string>
     */
    public static function proofs(Request $request): array
    {
        /** @var array{proofs?: array<string, string>, expires_at?: int, failed_since_open?: int}|null $track */
        $track = $request->session()->get(OpenTrackedReceipt::SESSION);

        return ($track['expires_at'] ?? 0) > now()->getTimestamp() ? ($track['proofs'] ?? []) : [];
    }

    /** Whether someone tried a wrong PIN on the receipt since it was opened (TM-3.2). */
    public static function failedSinceOpen(Request $request): bool
    {
        /** @var array{proofs?: array<string, string>, expires_at?: int, failed_since_open?: int}|null $track */
        $track = $request->session()->get(OpenTrackedReceipt::SESSION);

        return ($track['failed_since_open'] ?? 0) > 0;
    }
}
