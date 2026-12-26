<?php

namespace App\Actions\Cases;

use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * The citizen's rating of the decision, for the appeal review panel
 * (screen C10: "Rating: Poor", beside the citizen's appeal; issue #1192):
 * the score from 1 to 5, the comment if they wrote one, and when. Read in
 * the person's RLS context: cases.ratings' staff_read policy gives only
 * the rating of a case they may see. Null when the case is not rated, not
 * visible, or tombstoned.
 */
final class ShowCaseRating
{
    /**
     * @return ?array{score: int, comment: ?string, comment_language: ?string, rated_at: string}
     */
    public function handle(StaffUser $user, string $caseId): ?array
    {
        /** @var ?object{score: int|string, comment: ?string, comment_language: ?string, rated_at: string} $row */
        $row = StaffContext::run($user->id, fn (): ?object => DB::selectOne(
            'SELECT r.score, r.comment, r.comment_language, r.rated_at::text AS rated_at
             FROM cases.ratings r
             JOIN cases.cases c ON c.id = r.case_id
             WHERE r.case_id = ?::uuid AND c.tombstoned_at IS NULL',
            [$caseId],
        ));

        if ($row === null) {
            return null;
        }

        return [
            'score' => (int) $row->score,
            'comment' => $row->comment,
            'comment_language' => $row->comment_language,
            'rated_at' => $row->rated_at,
        ];
    }
}
