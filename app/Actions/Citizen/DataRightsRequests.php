<?php

namespace App\Actions\Citizen;

use App\Actions\Audit\SubjectRequests;
use App\Actions\Cases\TransitionErrors;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A filer's data-rights requests about their case, with the case's proof
 * (screen A27b; issue #325; Q123). The rules are in
 * citizen.request_data_rights and citizen.data_rights_requests: one open
 * request from the site per case, due 30 days after its Addis Ababa date;
 * the DPO handles it on C21 (SubjectRequests). The filer sees when a reply
 * is due and the outcome, never the DPO's note.
 */
final class DataRightsRequests
{
    public const SUMMARY_MIN = 10;

    public const SUMMARY_MAX = 2000;

    /**
     * @return list<array{received_at: string, rights: list<string>, due_on: string, closed_at: ?string, outcome: ?string}> newest first
     *
     * @throws CaseNotFound for an unknown case or a proof that does not open it, alike
     */
    public function list(string $caseId, string $proof): array
    {
        /** @var list<object{received_at: string, rights: string, due_on: string, closed_at: ?string, outcome: ?string}> $rows */
        $rows = $this->run(fn (): array => DB::select(
            'SELECT received_at, array_to_json(rights)::text AS rights, due_on::text AS due_on, closed_at, outcome
               FROM citizen.data_rights_requests(?::uuid, ?)',
            [$caseId, $proof],
        ));

        return array_map(function (object $row): array {
            /** @var list<string> $rights */
            $rights = json_decode($row->rights, true, flags: JSON_THROW_ON_ERROR);

            return [
                'received_at' => $row->received_at,
                'rights' => $rights,
                'due_on' => $row->due_on,
                'closed_at' => $row->closed_at,
                'outcome' => $row->outcome,
            ];
        }, $rows);
    }

    /**
     * Makes a request. Returns the date a reply is due (Y-m-d).
     *
     * @param  list<string>  $rights  some of SubjectRequests::RIGHTS
     *
     * @throws CaseNotFound|TransitionNotAllowed|InvalidArgumentException
     */
    public function request(string $caseId, string $proof, array $rights, string $summary): string
    {
        $length = mb_strlen(trim($summary));
        if ($rights === [] || array_diff($rights, SubjectRequests::RIGHTS) !== []
            || $length < self::SUMMARY_MIN || $length > self::SUMMARY_MAX) {
            throw new InvalidArgumentException('A request names one or more known rights and says what is asked in 10 to 2000 characters.');
        }

        return (string) $this->run(fn (): mixed => DB::scalar(
            'SELECT citizen.request_data_rights(?::uuid, ?, ?::text[], ?)::text',
            [$caseId, $proof, '{'.implode(',', $rights).'}', $summary],
        ));
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $call
     * @return T
     */
    private function run(\Closure $call): mixed
    {
        try {
            return DB::transaction($call);
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, 'data_rights');
        }
    }
}
