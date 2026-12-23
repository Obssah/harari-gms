<?php

use App\Database\OwnerMigration;

/*
| Laravel's failed-job store (config/queue.php, driver database-uuids;
| data-model.md §2; issue #1081). The first staging deploy (ADR-0039) found
| that no migration made it: the health check (#102) failed every five
| minutes, and a job that gave up could not be recorded.
|
| - public.failed_jobs, beside Laravel's migrations table: the `app` schema
|   data-model.md §2 names was never made.
| - Only gms_worker records, lists, retries and removes them: the worker
|   fails jobs, and the scheduler runs the health check and the prune. No
|   other role can read a payload or an error.
| - Kept 7 days (queue:prune-failed, routes/console.php; Q300).
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE public.failed_jobs (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                uuid text NOT NULL UNIQUE,
                connection text NOT NULL,
                queue text NOT NULL,
                payload text NOT NULL,
                exception text NOT NULL,
                failed_at timestamptz NOT NULL DEFAULT clock_timestamp()
            )
            SQL,
            "COMMENT ON TABLE public.failed_jobs IS 'Background jobs that gave up (Laravel database-uuids store; issue #1081). gms_worker only; pruned after 7 days (Q300).'",
            'REVOKE ALL ON public.failed_jobs FROM PUBLIC',
            'GRANT SELECT, INSERT, DELETE ON public.failed_jobs TO gms_worker',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP TABLE public.failed_jobs',
        ]);
    }
};
