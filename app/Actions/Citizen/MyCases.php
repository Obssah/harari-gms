<?php

namespace App\Actions\Citizen;

use App\Domain\Identity\MyCase;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;

/**
 * My grievances (A25; issue #378; Q148): the cases a signed-in account
 * filed as identified, newest first. Nothing for no live session.
 */
final class MyCases
{
    /** @return list<MyCase> */
    public function list(#[\SensitiveParameter] ?string $token): array
    {
        $hash = AccountSessions::hash($token);
        if ($hash === null) {
            return [];
        }

        /** @var list<object{case_id: string, reference: string, public_stage: string, filed_at: string, proof: string, expires_at: string}> $rows */
        $rows = DB::transaction(fn () => DB::select('SELECT * FROM citizen.account_cases(?)', [$hash]));

        return array_map(fn (object $row): MyCase => new MyCase(
            $row->case_id,
            $row->reference,
            $row->public_stage,
            new DateTimeImmutable($row->filed_at),
            $row->proof,
            new DateTimeImmutable($row->expires_at),
        ), $rows);
    }
}
