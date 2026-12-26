<?php

namespace App\Actions\Audit;

use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * The chain hash of each audit event the case's audit trail shows, for its
 * short hash column (screen C05g; issue #1181), so a reader can match a
 * row with the audit log and the integrity checks. Read in the person's
 * RLS context: audit.events' staff_read policy gives only the events of
 * cases they may see, and their own.
 */
final class ListEventHashes
{
    /**
     * @param  list<int>  $ids
     * @return array<int, string> event id => its hash, in hex
     */
    public function handle(StaffUser $user, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        /** @var list<object{id: int, hash: string}> $rows */
        $rows = StaffContext::run($user->id, fn (): array => DB::select(
            "SELECT id, encode(hash, 'hex') AS hash FROM audit.events WHERE id = ANY (?::bigint[])",
            ['{'.implode(',', array_map(intval(...), $ids)).'}'],
        ));

        $hashes = [];
        foreach ($rows as $row) {
            $hashes[(int) $row->id] = $row->hash;
        }

        return $hashes;
    }
}
