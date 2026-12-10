<?php

use App\Database\OwnerMigration;

/*
| Yearly partitions of audit.events, made ahead of time (issue #80;
| data-model.md §8). The audit chain migration made 2026 to 2036. An
| event in a year without a partition cannot be written, and because the
| audit event goes in the same transaction as its change, every audited
| change would then fail. The worker runs audit.ensure_partitions monthly.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE FUNCTION audit.has_partition(p_year integer)
            RETURNS boolean
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT EXISTS (
                SELECT 1 FROM pg_inherits i
                JOIN pg_class c ON c.oid = i.inhrelid
                JOIN pg_namespace n ON n.oid = c.relnamespace
                WHERE i.inhparent = 'audit.events'::regclass
                  AND n.nspname = 'audit' AND c.relname = 'events_y' || p_year)
            $$
            SQL,

            // Each new partition is made like the others: read through
            // audit.events only, so row-level security is forced and there
            // is no grant and no policy on the partition itself. The parent's
            // row triggers (the chain, append-only) are cloned onto it; the
            // statement-level TRUNCATE guard is not, so it is added here.
            <<<'SQL'
            CREATE FUNCTION audit.ensure_partitions(p_years_ahead integer)
            RETURNS TABLE (partition_name text, created boolean)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              this_year integer := extract(year FROM now() AT TIME ZONE 'UTC')::integer;
              y integer;
              name text;
            BEGIN
              IF p_years_ahead IS NULL OR p_years_ahead < 1 OR p_years_ahead > 10 THEN
                RAISE EXCEPTION 'make partitions 1 to 10 years ahead' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              FOR y IN this_year .. this_year + p_years_ahead LOOP
                name := 'events_y' || y;

                IF audit.has_partition(y) THEN
                  RETURN QUERY SELECT name, false;
                  CONTINUE;
                END IF;

                IF to_regclass('audit.' || name) IS NOT NULL THEN
                  RAISE EXCEPTION 'audit.% exists but is not a partition of audit.events', name USING ERRCODE = 'duplicate_table';
                END IF;

                EXECUTE format(
                  'CREATE TABLE audit.%I PARTITION OF audit.events FOR VALUES FROM (%L) TO (%L)',
                  name, y || '-01-01 00:00:00+00', (y + 1) || '-01-01 00:00:00+00');
                EXECUTE format('ALTER TABLE audit.%I ENABLE ROW LEVEL SECURITY', name);
                EXECUTE format('ALTER TABLE audit.%I FORCE ROW LEVEL SECURITY', name);
                EXECUTE format('CREATE TRIGGER events_no_truncate BEFORE TRUNCATE ON audit.%I FOR EACH STATEMENT EXECUTE FUNCTION audit.refuse_change()', name);

                PERFORM audit.append('system', NULL, NULL, 'audit.partition_created', NULL, 'audit.events:' || name,
                  jsonb_build_object('year', y), NULL);

                RETURN QUERY SELECT name, true;
              END LOOP;
            END
            $$
            SQL,
            'GRANT EXECUTE ON FUNCTION audit.ensure_partitions(integer) TO gms_worker',

            // The last year with a partition, counting on from this year
            // without a gap: what the health check reports.
            <<<'SQL'
            CREATE FUNCTION audit.partitioned_through()
            RETURNS integer
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              y integer := extract(year FROM now() AT TIME ZONE 'UTC')::integer;
            BEGIN
              IF NOT audit.has_partition(y) THEN
                RETURN y - 1;
              END IF;

              WHILE audit.has_partition(y + 1) LOOP
                y := y + 1;
              END LOOP;

              RETURN y;
            END
            $$
            SQL,
            'GRANT EXECUTE ON FUNCTION audit.partitioned_through() TO gms_worker, gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        // Partitions made by the job stay: they may hold events.
        $this->run([
            'DROP FUNCTION audit.partitioned_through()',
            'DROP FUNCTION audit.ensure_partitions(integer)',
            'DROP FUNCTION audit.has_partition(integer)',
        ]);
    }
};
