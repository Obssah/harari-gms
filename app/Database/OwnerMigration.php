<?php

namespace App\Database;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Base class for every GMS migration (data-model.md §5.1).
 *
 * All objects are owned by gms_owner, so that no runtime role owns a table
 * and none can bypass row-level security. In production the migrator's
 * sessions already start as gms_owner (database/sql/roles.sql); asOwner()
 * makes the same true wherever the migrations run, including CI.
 *
 * Every migration's up() and down() start with $this->asOwner().
 */
abstract class OwnerMigration extends Migration
{
    /**
     * PostgreSQL runs DDL inside the migration's transaction, so SET LOCAL
     * lasts exactly as long as the migration.
     *
     * @var bool
     */
    public $withinTransaction = true;

    protected function asOwner(): void
    {
        DB::statement('SET LOCAL ROLE gms_owner');
    }

    /**
     * Run several statements in order.
     *
     * @param  list<string>  $statements
     */
    protected function run(array $statements): void
    {
        foreach ($statements as $statement) {
            DB::statement($statement);
        }
    }
}
