<?php

use App\Database\OwnerMigration;

/*
| Open-data releases (issue #333; screen-index.md A28; FM-084; domain-model.md
| §5 "OpenDataRelease"; Q127). Module M8, Lane 1. Part c of A28, after the
| public statistics (#329, Q125) and "You said, we did" (#331, Q126).
|
| The public statistics move every night as old cases close. An open-data
| release freezes one complete month instead, so a file downloaded today
| says the same next year.
|
| - analytics.open_data_releases: one release per complete month, made by
|   the worker after the nightly facts (gms:open-data-release). A month is
|   released once the facts were built after it ended, in Addis Ababa: the
|   same rule as the public statistics. Months before the first case are
|   not released, and nor are months more than 24 back.
| - analytics.open_data_rows: the release's rows for each grouping (region,
|   woreda, top-level category, channel), exactly what
|   citizen.public_statistics gave for that month at release time, with
|   English names. k = 5 as there: no count under 5, both sides of a share
|   at 5 or more.
| - Both tables are append-only, have row level security forced and no
|   grant. A release is on the audit chain.
| - citizen.open_data_releases() lists the releases and
|   citizen.open_data_release(month) gives one, for gms_citizen.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE analytics.open_data_releases (
              month date PRIMARY KEY,
              released_at timestamptz NOT NULL DEFAULT clock_timestamp(),
              facts_built_at timestamptz NOT NULL,
              CONSTRAINT open_data_releases_month_first CHECK (month = date_trunc('month', month)::date)
            )
            SQL,
            "COMMENT ON TABLE analytics.open_data_releases IS 'A28c: one frozen open-data release per complete month, made by the worker after the nightly facts; append-only (Q127).'",
            <<<'SQL'
            CREATE TABLE analytics.open_data_rows (
              month date NOT NULL REFERENCES analytics.open_data_releases (month),
              breakdown text NOT NULL,
              position integer NOT NULL,
              group_key text NOT NULL,
              name text,
              filed integer,
              closed_rate numeric(4, 3),
              on_time_rate numeric(4, 3),
              median_days numeric(6, 1),
              appeal_rate numeric(4, 3),
              mean_rating numeric(3, 2),
              PRIMARY KEY (month, breakdown, group_key),
              CONSTRAINT open_data_rows_position UNIQUE (month, breakdown, position),
              CONSTRAINT open_data_rows_breakdown CHECK (breakdown IN ('region', 'woreda', 'category', 'channel')),
              CONSTRAINT open_data_rows_position_positive CHECK (position >= 1),
              CONSTRAINT open_data_rows_k CHECK (filed IS NULL OR filed >= 5),
              CONSTRAINT open_data_rows_shares CHECK (closed_rate BETWEEN 0 AND 1 AND on_time_rate BETWEEN 0 AND 1
                                                      AND appeal_rate BETWEEN 0 AND 1 AND mean_rating BETWEEN 1 AND 5
                                                      AND median_days >= 0)
            )
            SQL,
            "COMMENT ON TABLE analytics.open_data_rows IS 'A28c: the rows of a release, as citizen.public_statistics gave them for that month at release time, English names, k = 5; append-only (Q127).'",
            'CREATE TRIGGER append_only BEFORE UPDATE OR DELETE ON analytics.open_data_releases FOR EACH ROW EXECUTE FUNCTION audit.refuse_change()',
            'CREATE TRIGGER no_truncate BEFORE TRUNCATE ON analytics.open_data_releases FOR EACH STATEMENT EXECUTE FUNCTION audit.refuse_change()',
            'CREATE TRIGGER append_only BEFORE UPDATE OR DELETE ON analytics.open_data_rows FOR EACH ROW EXECUTE FUNCTION audit.refuse_change()',
            'CREATE TRIGGER no_truncate BEFORE TRUNCATE ON analytics.open_data_rows FOR EACH STATEMENT EXECUTE FUNCTION audit.refuse_change()',
            'ALTER TABLE analytics.open_data_releases ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE analytics.open_data_releases FORCE ROW LEVEL SECURITY',
            'ALTER TABLE analytics.open_data_rows ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE analytics.open_data_rows FORCE ROW LEVEL SECURITY',
            <<<'SQL'
            CREATE FUNCTION analytics.release_open_data() RETURNS integer
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              built timestamptz;
              last_complete date;
              first_month date;
              m date;
              releases integer := 0;
            BEGIN
              LOCK TABLE analytics.open_data_releases IN EXCLUSIVE MODE;

              SELECT b.built_at INTO built FROM analytics.facts_built b;
              SELECT min(f.month) INTO first_month FROM analytics.case_facts f;
              IF built IS NULL OR first_month IS NULL THEN
                RETURN 0;
              END IF;

              last_complete := (date_trunc('month', sla.local_day(built)) - interval '1 month')::date;
              first_month := greatest(first_month, (last_complete - interval '23 months')::date);

              FOR m IN
                SELECT g::date FROM generate_series(first_month, last_complete, interval '1 month') g
                WHERE NOT EXISTS (SELECT 1 FROM analytics.open_data_releases r WHERE r.month = g::date)
                ORDER BY 1
              LOOP
                INSERT INTO analytics.open_data_releases (month, facts_built_at) VALUES (m, built);

                INSERT INTO analytics.open_data_rows (month, breakdown, position, group_key, name, filed, closed_rate,
                                                      on_time_rate, median_days, appeal_rate, mean_rating)
                SELECT m, b.by, s.n::integer, s.group_key, s.name, s.filed, s.closed_rate,
                       s.on_time_rate, s.median_days, s.appeal_rate, s.mean_rating
                FROM unnest(ARRAY['region', 'woreda', 'category', 'channel']) b(by)
                CROSS JOIN LATERAL citizen.public_statistics(m, m, b.by, '{}')
                       WITH ORDINALITY s(sm, group_key, name, name_lang, filed, closed_rate, on_time_rate,
                                         median_days, appeal_rate, mean_rating, built_at, n);

                PERFORM audit.append('system', NULL, NULL, 'open_data.released', NULL,
                                     'analytics.open_data_releases:' || to_char(m, 'YYYY-MM'),
                                     jsonb_build_object('month', to_char(m, 'YYYY-MM'), 'facts_built_at', built), NULL);
                releases := releases + 1;
              END LOOP;
              RETURN releases;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION analytics.release_open_data() IS 'A28c: daily on the worker after the facts are rebuilt (gms:open-data-release): releases each complete month of the last 24, from the first case on, that has no release yet; returns the releases made (Q127).'",
            'REVOKE EXECUTE ON FUNCTION analytics.release_open_data() FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION analytics.release_open_data() TO gms_worker',
            <<<'SQL'
            CREATE FUNCTION citizen.open_data_releases()
            RETURNS TABLE (month date, released_at timestamptz, facts_built_at timestamptz)
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT r.month, r.released_at, r.facts_built_at
              FROM analytics.open_data_releases r
              ORDER BY r.month DESC
            $$
            SQL,
            "COMMENT ON FUNCTION citizen.open_data_releases() IS 'A28c: the open-data releases, newest month first (Q127).'",
            'REVOKE EXECUTE ON FUNCTION citizen.open_data_releases() FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.open_data_releases() TO gms_citizen',
            <<<'SQL'
            CREATE FUNCTION citizen.open_data_release(p_month date)
            RETURNS TABLE (breakdown text, group_key text, name text, filed integer, closed_rate numeric,
                           on_time_rate numeric, median_days numeric, appeal_rate numeric, mean_rating numeric)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF NOT EXISTS (SELECT 1 FROM analytics.open_data_releases r WHERE r.month = p_month) THEN
                RAISE EXCEPTION 'no open-data release for that month' USING ERRCODE = 'no_data_found';
              END IF;

              RETURN QUERY
              SELECT o.breakdown, o.group_key, o.name, o.filed, o.closed_rate,
                     o.on_time_rate, o.median_days, o.appeal_rate, o.mean_rating
              FROM analytics.open_data_rows o
              WHERE o.month = p_month
              ORDER BY array_position(ARRAY['region', 'woreda', 'category', 'channel'], o.breakdown), o.position;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION citizen.open_data_release(date) IS 'A28c: the rows of one release, by breakdown in its order (Q127); P0002 when the month has no release.'",
            'REVOKE EXECUTE ON FUNCTION citizen.open_data_release(date) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.open_data_release(date) TO gms_citizen',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION citizen.open_data_release(date)',
            'DROP FUNCTION citizen.open_data_releases()',
            'DROP FUNCTION analytics.release_open_data()',
            'DROP TABLE analytics.open_data_rows',
            'DROP TABLE analytics.open_data_releases',
        ]);
    }
};
