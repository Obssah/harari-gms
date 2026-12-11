<?php

namespace App\Actions\Citizen;

use App\Actions\Cases\TransitionErrors;
use App\Domain\Cases\CaseNotFound;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The letters of a case for its filer, and the public check of a letter's
 * code (C15, E04, FM-059; notifications.md §8; issue #276; Q102). The
 * rules are in citizen.case_letters and citizen.verify_letter (#272).
 */
final class CitizenLetters
{
    /**
     * The issued letters, oldest first, with their content while it is
     * kept (it is cleared at the tombstone).
     *
     * @return list<array{id: string, kind: string, locale: string, issued_on: string, verify_code: string, content_sha256: string, current: bool, content: array<string, mixed>|null}>
     *
     * @throws CaseNotFound for an unknown case or a proof that does not open it, alike
     */
    public function list(string $caseId, string $proof): array
    {
        try {
            /** @var list<object{id: string, kind: string, locale: string, issued_on: string, verify_code: string, content_sha256: string, current: bool, content: string|null}> $rows */
            $rows = DB::transaction(fn (): array => DB::select(
                'SELECT id, kind, locale, issued_on::text AS issued_on, verify_code, content_sha256, current, content::text AS content
                 FROM citizen.case_letters(?::uuid, ?)',
                [$caseId, $proof],
            ));
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, 'case_letters');
        }

        return array_map(fn (object $row): array => [
            'id' => $row->id,
            'kind' => $row->kind,
            'locale' => $row->locale,
            'issued_on' => $row->issued_on,
            'verify_code' => $row->verify_code,
            'content_sha256' => $row->content_sha256,
            'current' => $row->current,
            'content' => $row->content === null ? null : self::object($row->content),
        ], $rows);
    }

    /**
     * One issued letter of the case, with its content, for its PDF (issue
     * #278). Null when the case has no such letter, or its content was
     * cleared at the tombstone.
     *
     * @return array{id: string, kind: string, locale: string, issued_on: string, verify_code: string, content_sha256: string, current: bool, content: array<string, mixed>}|null
     *
     * @throws CaseNotFound for an unknown case or a proof that does not open it, alike
     */
    public function one(string $caseId, string $proof, string $letterId): ?array
    {
        foreach ($this->list($caseId, $proof) as $letter) {
            if ($letter['id'] === $letterId && $letter['content'] !== null) {
                return [...$letter, 'content' => $letter['content']];
            }
        }

        return null;
    }

    /**
     * What anyone holding a letter may check: the day it was issued, the
     * hash of its content and whether it is still current. Never the
     * content, the case or the person. Null for an unknown code.
     *
     * @return array{issued_on: string, content_sha256: string, current: bool}|null
     */
    public function verify(string $code): ?array
    {
        /** @var object{issued_on: string, content_sha256: string, current: bool}|null $row */
        $row = DB::selectOne(
            'SELECT issued_on::text AS issued_on, content_sha256, current FROM citizen.verify_letter(?)',
            [$code],
        );

        return $row === null ? null : ['issued_on' => $row->issued_on, 'content_sha256' => $row->content_sha256, 'current' => $row->current];
    }

    /** @return array<string, mixed> */
    private static function object(string $json): array
    {
        /** @var array<string, mixed> $content */
        $content = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        return $content;
    }
}
