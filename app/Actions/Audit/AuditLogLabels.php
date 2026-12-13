<?php

namespace App\Actions\Audit;

use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * What the audit log page (C20; issue #548) needs besides the events: the
 * staff behind an actor id and the case behind a case id, by name and
 * reference, and the other way round for its filters. Cases are read
 * under RLS, so a case the person does not see has no reference here,
 * as its events do not show either.
 */
final class AuditLogLabels
{
    /**
     * @param  list<string>  $ids
     * @return array<string, string> staff id => name
     */
    public function staffNames(StaffUser $user, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        /** @var list<object{id: string, name: string}> $rows */
        $rows = StaffContext::run($user->id, fn (): array => DB::select(
            'SELECT id, name FROM access.staff_users WHERE id = ANY (?::uuid[])',
            ['{'.implode(',', $ids).'}'],
        ));

        return array_column($rows, 'name', 'id');
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, string> case id => reference
     */
    public function caseReferences(StaffUser $user, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        /** @var list<object{id: string, reference: string}> $rows */
        $rows = StaffContext::run($user->id, fn (): array => DB::select(
            'SELECT id, reference FROM cases.cases WHERE id = ANY (?::uuid[])',
            ['{'.implode(',', $ids).'}'],
        ));

        return array_column($rows, 'reference', 'id');
    }

    /** The staff account with $email, any letter case; null if there is none. */
    public function staffByEmail(StaffUser $user, string $email): ?string
    {
        $id = StaffContext::run($user->id, fn (): mixed => DB::scalar(
            'SELECT id FROM access.staff_users WHERE lower(email) = lower(?)',
            [trim($email)],
        ));

        return is_string($id) ? $id : null;
    }

    /** The case with $reference that the person sees, any letter case; null if there is none. */
    public function caseByReference(StaffUser $user, string $reference): ?string
    {
        $id = StaffContext::run($user->id, fn (): mixed => DB::scalar(
            'SELECT id FROM cases.cases WHERE reference = upper(?)',
            [trim($reference)],
        ));

        return is_string($id) ? $id : null;
    }
}
