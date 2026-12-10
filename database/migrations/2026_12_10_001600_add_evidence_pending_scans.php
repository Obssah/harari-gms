<?php

use App\Database\OwnerMigration;

/*
| Evidence still waiting for its scan (issue #78; ADR-0011 step 3). The
| scan job is queued when an upload commits; this lists the items whose
| job was lost (the queue was down, or the job gave up), so the sweep can
| queue them again. Ids only, oldest first, for the worker only.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE FUNCTION evidence.pending_scans(p_older_than interval, p_limit integer)
            RETURNS SETOF uuid
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT e.id
              FROM evidence.evidence_items e
              WHERE e.scan_status = 'pending'
                AND e.created_at <= now() - greatest(p_older_than, interval '0')
              ORDER BY e.created_at, e.id
              LIMIT least(greatest(p_limit, 1), 1000)
            $$
            SQL,
            'GRANT EXECUTE ON FUNCTION evidence.pending_scans(interval, integer) TO gms_worker',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION evidence.pending_scans(interval, integer)',
        ]);
    }
};
