<?php

namespace App\Actions\Citizen;

use App\Actions\Cases\TransitionErrors;
use App\Actions\Directory\CitizenDirectory;
use App\Domain\Cases\CaseNotFound;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The office the filer named at filing, for the tracked case (screen A09;
 * ADR-0035 part c3; issue #954; Q279). The rules are in
 * citizen.case_named_office: the office's name in the reader's language
 * where a translation is approved, and whether the official named with it
 * is still kept out of the case. Never the official's name or the note
 * about them, which the receipt does not repeat either (Q277).
 */
final class NamedOffice
{
    /**
     * @return array{name: string, name_lang: string, official_excluded: bool}|null null when the filer named no office
     *
     * @throws CaseNotFound for an unknown case or a proof that does not open it, alike
     */
    public function find(string $caseId, string $proof, string $locale): ?array
    {
        try {
            $row = DB::transaction(fn (): ?object => $this->select($caseId, $proof, $locale));
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, 'case_named_office');
        }

        return $row === null ? null : [
            'name' => $row->name,
            'name_lang' => $row->name_lang,
            'official_excluded' => $row->official_excluded,
        ];
    }

    /**
     * @return object{name: string, name_lang: string, official_excluded: bool}|null
     */
    private function select(string $caseId, string $proof, string $locale): ?object
    {
        return DB::selectOne(
            'SELECT name, name_lang, official_excluded FROM citizen.case_named_office(?::uuid, ?, ?::text[])',
            [$caseId, $proof, CitizenDirectory::chain($locale)],
        );
    }
}
