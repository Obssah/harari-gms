<?php

namespace App\Actions\Citizen;

use App\Actions\Cases\TransitionErrors;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Domain\Messaging\MessageLimitReached;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The case thread as the filer holds it, with the case's proof (screen A18;
 * issue #135). The rules are in citizen.case_messages and
 * citizen.post_message (issue #133): staff are shown by role, never by
 * name; a case closed longer than its reopen window takes no message; and
 * a filer sends at most 20 a day (Q51).
 */
final class CaseMessages
{
    /**
     * The thread, oldest first. Reading it marks the staff messages read.
     *
     * @return list<array{id: string, author_kind: string, author_role: ?string, body: ?string, language: ?string, created_at: string}>
     *
     * @throws CaseNotFound for an unknown case or a proof that does not open it, alike
     */
    public function list(string $caseId, string $proof): array
    {
        /** @var list<object{id: string, author_kind: string, author_role: ?string, body: ?string, language: ?string, created_at: string}> $rows */
        $rows = $this->run('read_messages', fn (): array => DB::select(
            'SELECT id, author_kind, author_role, body, language, created_at FROM citizen.case_messages(?::uuid, ?)',
            [$caseId, $proof],
        ));

        return array_map(fn (object $row): array => [
            'id' => $row->id,
            'author_kind' => $row->author_kind,
            'author_role' => $row->author_role,
            'body' => $row->body,
            'language' => $row->language,
            'created_at' => $row->created_at,
        ], $rows);
    }

    /**
     * Sends a message to the case staff. Returns its id.
     *
     * @throws CaseNotFound|TransitionNotAllowed|TransitionRefused|InvalidArgumentException|MessageLimitReached
     */
    public function post(string $caseId, string $proof, string $body, string $language): string
    {
        return (string) $this->run('post_message', fn (): mixed => DB::scalar(
            'SELECT citizen.post_message(?::uuid, ?, ?, ?)',
            [$caseId, $proof, $body, $language],
        ));
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $call
     * @return T
     */
    private function run(string $action, \Closure $call): mixed
    {
        try {
            return DB::transaction($call);
        } catch (QueryException $e) {
            if ($e->getCode() === '53400') {
                throw new MessageLimitReached('Too many messages today.', previous: $e);
            }

            throw TransitionErrors::map($e, $action);
        }
    }
}
