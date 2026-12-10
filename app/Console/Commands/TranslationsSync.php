<?php

namespace App\Console\Commands;

use App\Actions\Translation\SyncUiSourceStrings;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use JsonException;

/**
 * At each release, on the worker (issue #92): the English source of every
 * UI key, from lang/en.json, so translators see new and changed strings.
 */
final class TranslationsSync extends Command
{
    protected $signature = 'gms:translations:sync';

    protected $description = 'Copy the English UI strings from lang/en.json for the translators.';

    public function handle(SyncUiSourceStrings $sync): int
    {
        try {
            $result = $sync->handle();
        } catch (JsonException|QueryException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Added {$result['added']}, changed {$result['changed']}, retired {$result['retired']}, restored {$result['restored']} key(s).");

        return self::SUCCESS;
    }
}
