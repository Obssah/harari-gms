<?php

namespace App\Actions\Cases;

use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A supervisor splits a case with several issues before it is routed
 * (screen C08; issue #323; domain-model.md §3.3; Q122). The original keeps
 * the first issue; each category given becomes a new case with a copy of
 * the filing, the original's receipts and a split_from link back. The
 * rules are in cases.split_case.
 */
final class SplitCase
{
    /**
     * @param  list<string>  $categoryIds  one per new case, in order
     * @return list<string> the new case ids, in the order of $categoryIds
     *
     * @throws CaseNotFound|TransitionNotAllowed|TransitionRefused|InvalidArgumentException
     */
    public function handle(StaffUser $user, string $caseId, array $categoryIds, string $reason, ?string $sourceIp = null): array
    {
        if (! self::isUuid($caseId)) {
            throw new CaseNotFound('No such case.');
        }
        if ($categoryIds === [] || count($categoryIds) > 9 || array_filter($categoryIds, fn (string $id): bool => ! self::isUuid($id)) !== []) {
            throw new InvalidArgumentException('A split names 1 to 9 categories, one per new case.');
        }

        try {
            return StaffContext::run($user->id, function () use ($caseId, $categoryIds, $reason, $sourceIp): array {
                /** @var list<object{id: string}> $rows */
                $rows = DB::select(
                    'SELECT p.id FROM unnest(cases.split_case(?::uuid, ?::uuid[], ?, ?::inet)) WITH ORDINALITY AS p (id, n) ORDER BY p.n',
                    [$caseId, '{'.implode(',', $categoryIds).'}', $reason, $sourceIp],
                );

                return array_map(fn (object $row): string => $row->id, $rows);
            });
        } catch (QueryException $e) {
            $message = (string) ($e->errorInfo[2] ?? $e->getMessage());
            if ($e->getCode() === '23503' || ($e->getCode() === '23514' && str_contains($message, 'category:'))) {
                throw new InvalidArgumentException('Each new case needs a category the citizen site offers.', previous: $e);
            }

            throw TransitionErrors::map($e, 'split_case');
        }
    }

    private static function isUuid(string $id): bool
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id) === 1;
    }
}
