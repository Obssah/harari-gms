<?php

namespace App\Actions\Translation;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use JsonException;

/**
 * Copies the English source of every UI key from lang/en.json into
 * config.ui_source_strings (issue #92). Runs on the worker at each
 * release. Keys that left the file are retired, never deleted.
 */
final class SyncUiSourceStrings
{
    /**
     * @return array{added: int, changed: int, retired: int, restored: int}
     *
     * @throws JsonException when the file is not a JSON object
     * @throws QueryException when a key is not a dot key or a value is not text
     */
    public function handle(?string $path = null): array
    {
        $json = (string) file_get_contents($path ?? lang_path('en.json'));
        $strings = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        if (! is_array($strings) || (array_is_list($strings) && $strings !== [])) {
            throw new JsonException('lang/en.json must be an object of key → English text.');
        }

        /** @var object{added: int, changed: int, retired: int, restored: int} $row */
        $row = DB::transaction(fn (): object => DB::selectOne(
            'SELECT added, changed, retired, restored FROM config.sync_ui_source_strings(?::jsonb)',
            [json_encode((object) $strings, JSON_THROW_ON_ERROR)],
        ));

        return [
            'added' => (int) $row->added,
            'changed' => (int) $row->changed,
            'retired' => (int) $row->retired,
            'restored' => (int) $row->restored,
        ];
    }
}
