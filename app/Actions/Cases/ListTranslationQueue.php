<?php

namespace App\Actions\Cases;

use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * The Translation requests tab (screen C03; issue #196; Q66): the open
 * requests in the languages the person translates, oldest first, with the
 * citizen's text alone. No case reference, filer or other case content.
 */
final class ListTranslationQueue
{
    /**
     * @return list<array{request_id: string, source_language: string, target_locale: string, requested_at: string, body: string}>
     */
    public function handle(StaffUser $user): array
    {
        return StaffContext::run($user->id, function (): array {
            /** @var list<object{request_id: string, source_language: string, target_locale: string, requested_at: string, body: string}> $rows */
            $rows = DB::select('SELECT request_id, source_language, target_locale, requested_at, body FROM cases.translation_queue()');

            return array_map(fn (object $row): array => [
                'request_id' => $row->request_id,
                'source_language' => $row->source_language,
                'target_locale' => $row->target_locale,
                'requested_at' => $row->requested_at,
                'body' => $row->body,
            ], $rows);
        });
    }
}
