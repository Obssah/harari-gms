<?php

namespace App\Actions\Cases;

use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * The case with a given number, for the Case workspace entry (issue #1177),
 * read in the person's RLS context: a case they cannot see, or are
 * excluded from, is not found, exactly as a number that does not exist,
 * so the answer tells nothing about cases outside their reach.
 */
final class FindCaseByReference
{
    /** Longer than any case number (GMS-2019-000011), so nothing longer is looked up. */
    public const MAX_LENGTH = 40;

    /** @return ?string the case id, or null */
    public function handle(StaffUser $user, string $reference): ?string
    {
        $reference = self::normalise($reference);
        if ($reference === '' || mb_strlen($reference) > self::MAX_LENGTH) {
            return null;
        }

        return StaffContext::run($user->id, function () use ($reference): ?string {
            $id = DB::scalar('SELECT c.id FROM cases.cases c WHERE c.reference = ?', [$reference]);

            return $id === null ? null : (string) $id;
        });
    }

    /** As case numbers are written: no spaces around, capital letters. */
    public static function normalise(string $reference): string
    {
        return mb_strtoupper(trim($reference));
    }
}
