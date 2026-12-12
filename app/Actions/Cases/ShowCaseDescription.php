<?php

namespace App\Actions\Cases;

use App\Domain\Cases\CaseNotFound;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * What the citizen wrote when filing, for the case workspace (screen C05;
 * Q157: "the description is read from the case row itself, which
 * row-level security already lets the case team read, with its
 * translations"). It runs in the staff RLS context, so a case the person
 * cannot see, or is excluded from, is not found. A case with no
 * description, or a tombstoned one, gives null.
 */
final class ShowCaseDescription
{
    /**
     * @return ?array{text: string, language: string}
     *
     * @throws CaseNotFound
     */
    public function handle(StaffUser $user, string $caseId): ?array
    {
        return StaffContext::run($user->id, function () use ($caseId): ?array {
            /** @var ?object{description: ?string, description_language: ?string} $row */
            $row = DB::selectOne('SELECT description, description_language FROM cases.cases WHERE id = ?::uuid', [$caseId]);
            if ($row === null) {
                throw new CaseNotFound('No such case.');
            }
            if ($row->description === null || $row->description_language === null) {
                return null;
            }

            return ['text' => $row->description, 'language' => $row->description_language];
        });
    }
}
