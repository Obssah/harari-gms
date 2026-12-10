<?php

namespace App\Actions\Translation;

use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use App\Support\Translation\Glossary;
use Illuminate\Support\Facades\DB;

/**
 * The glossary from the staff site (issue #98; i18n.md §4.1 rule 4). The
 * database checks every role and writes the audit events: any translator
 * or language reviewer adds entries and changes their notes; a translator
 * or reviewer for the locale drafts a term; a different reviewer for the
 * locale approves it.
 */
final class ManageGlossary
{
    /** @return string the entry's id */
    public function addEntry(StaffUser $staff, string $english, string $notes, ?string $sourceIp): string
    {
        return StaffContext::run($staff->id, fn (): string => (string) DB::scalar(
            'SELECT config.add_glossary_entry(?, ?, ?::inet)',
            [$english, $notes, $sourceIp],
        ));
    }

    public function updateEntry(StaffUser $staff, string $entryId, ?string $notes, ?bool $active, ?string $sourceIp): void
    {
        StaffContext::run($staff->id, fn () => DB::select(
            'SELECT config.update_glossary_entry(?::uuid, ?, ?::boolean, ?::inet)',
            [$entryId, $notes, $active, $sourceIp],
        ));
    }

    /** @return string the term's id */
    public function editTerm(StaffUser $staff, string $entryId, string $locale, string $term, ?string $sourceIp): string
    {
        return StaffContext::run($staff->id, fn (): string => (string) DB::scalar(
            'SELECT config.edit_glossary_term(?::uuid, ?, ?, ?::inet)',
            [$entryId, $locale, $term, $sourceIp],
        ));
    }

    /** @return string the term's id */
    public function approveTerm(StaffUser $reviewer, string $entryId, string $locale, ?string $sourceIp): string
    {
        return StaffContext::run($reviewer->id, fn (): string => (string) DB::scalar(
            'SELECT config.approve_glossary_term(?::uuid, ?, ?::inet)',
            [$entryId, $locale, $sourceIp],
        ));
    }

    /** The approved terms of active entries for one locale, for the checks. */
    public function approved(string $locale): Glossary
    {
        /** @var list<object{english: string, term: string, notes: string}> $rows */
        $rows = DB::select('SELECT english, term, notes FROM config.approved_glossary(?)', [$locale]);

        return new Glossary(array_map(
            fn (object $row): array => ['en' => $row->english, 'term' => $row->term, 'notes' => $row->notes],
            $rows,
        ));
    }
}
