<?php

use App\Database\OwnerMigration;

/*
| The executive dashboard (issue #246; staff-console-map.md C17;
| data-model.md §3.8; domain-model.md §7; Q91). Module M8, Lane 1.
|
| - analytics.case_facts: one row per case, with no text, no identity
|   and no exact date (the month it was filed only). The case is named
|   by a keyed hash, so a fact cannot be joined back to its case without
|   the key in analytics.fact_key, which no runtime role reads. Merged
|   duplicates are left out: their primary case is counted.
| - analytics.refresh_case_facts(), for gms_worker: rebuilds the facts
|   from the case tables, nightly (gms:analytics-refresh).
| - analytics.dashboard(from, to, by), for the President's Office viewer
|   (the whole region) and an office head (their offices): per month and
|   per group (the region, each office, each woreda or each channel),
|   the cases filed, still open and open at L3, and the on-time rate,
|   median days to close, appeal rate and mean rating.
| - k = 5 (domain-model.md §5 rule 2): a count under 5 is not shown,
|   zero included, so a cell never says whether a case exists. Every
|   office, woreda and channel has a row whether or not it has a case.
|   When only one count in a month's column would be hidden, the
|   smallest shown one is hidden too, so the hidden one cannot be found
|   by subtracting from the region's total. A rate is shown only over at
|   least 5 cases. Closed counts are not shown, so filed minus open
|   gives nothing.
| - gms_staff gets USAGE on analytics only to call the dashboard; it has
|   no right on any analytics table.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            'GRANT USAGE ON SCHEMA analytics TO gms_staff',

            <<<'SQL'
            CREATE TABLE analytics.fact_key (
                singleton boolean PRIMARY KEY DEFAULT true CHECK (singleton),
                salt bytea NOT NULL CHECK (octet_length(salt) = 32)
            )
            SQL,
            "COMMENT ON TABLE analytics.fact_key IS 'C17: the key of the case hash in analytics.case_facts. No runtime role reads it (Q91).'",
            'INSERT INTO analytics.fact_key (salt) VALUES (sha256(uuid_send(gen_random_uuid()) || uuid_send(gen_random_uuid())))',
            'ALTER TABLE analytics.fact_key ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE analytics.fact_key FORCE ROW LEVEL SECURITY',

            <<<'SQL'
            CREATE TABLE analytics.case_facts (
                case_key text PRIMARY KEY CHECK (case_key ~ '^[0-9a-f]{64}$'),
                month date NOT NULL CHECK (extract(day FROM month) = 1),
                woreda_id uuid,
                office_id uuid,
                category_id uuid,
                channel text,
                state text NOT NULL,
                closed boolean NOT NULL,
                days_to_close integer CHECK (days_to_close >= 0),
                on_time boolean,
                appealed boolean NOT NULL,
                rating smallint CHECK (rating BETWEEN 1 AND 5),
                at_l3 boolean NOT NULL,
                CONSTRAINT case_facts_days_when_closed CHECK (closed = (days_to_close IS NOT NULL)),
                CONSTRAINT case_facts_l3_when_open CHECK (NOT (closed AND at_l3))
            )
            SQL,
            "COMMENT ON TABLE analytics.case_facts IS 'C17: one row per case; no text, no identity, no exact date (data-model.md §3.8; Q91).'",
            'ALTER TABLE analytics.case_facts ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE analytics.case_facts FORCE ROW LEVEL SECURITY',

            <<<'SQL'
            CREATE TABLE analytics.facts_built (
                singleton boolean PRIMARY KEY DEFAULT true CHECK (singleton),
                built_at timestamptz NOT NULL,
                facts integer NOT NULL CHECK (facts >= 0)
            )
            SQL,
            "COMMENT ON TABLE analytics.facts_built IS 'C17: when analytics.case_facts was last rebuilt, shown as the dashboard''s \"as of\" (Q91).'",
            'ALTER TABLE analytics.facts_built ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE analytics.facts_built FORCE ROW LEVEL SECURITY',

            <<<'SQL'
            CREATE FUNCTION analytics.refresh_case_facts() RETURNS integer
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              key bytea;
              built integer;
            BEGIN
              SELECT k.salt INTO STRICT key FROM analytics.fact_key k;

              DELETE FROM analytics.case_facts;

              INSERT INTO analytics.case_facts (case_key, month, woreda_id, office_id, category_id, channel, state,
                                                closed, days_to_close, on_time, appealed, rating, at_l3)
              SELECT encode(sha256(key || uuid_send(c.id)), 'hex'),
                     date_trunc('month', c.created_at AT TIME ZONE 'Africa/Addis_Ababa')::date,
                     c.woreda_id, c.lead_office_id, c.category_id, c.channel, c.state,
                     c.state = 'closed',
                     CASE WHEN c.state = 'closed' THEN floor(extract(epoch FROM c.closed_at - c.created_at) / 86400)::integer END,
                     clock.met_original,
                     c.appeal_count > 0,
                     r.score,
                     c.state <> 'closed' AND c.escalation_level = 3
              FROM cases.cases c
              LEFT JOIN cases.ratings r ON r.case_id = c.id
              LEFT JOIN LATERAL (
                SELECT k.met_original FROM sla.case_clocks k
                WHERE k.case_id = c.id AND k.kind = 'resolution'
                ORDER BY k.generation DESC LIMIT 1) clock ON true
              WHERE c.closure_reason IS DISTINCT FROM 'merged';
              GET DIAGNOSTICS built = ROW_COUNT;

              INSERT INTO analytics.facts_built (built_at, facts) VALUES (clock_timestamp(), built)
              ON CONFLICT (singleton) DO UPDATE SET built_at = EXCLUDED.built_at, facts = EXCLUDED.facts;

              RETURN built;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION analytics.refresh_case_facts() IS 'C17: rebuilds analytics.case_facts, nightly on the worker (Q91).'",
            'REVOKE EXECUTE ON FUNCTION analytics.refresh_case_facts() FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION analytics.refresh_case_facts() TO gms_worker',

            <<<'SQL'
            CREATE FUNCTION analytics.dashboard(p_from date, p_to date, p_by text)
            RETURNS TABLE (month date, group_key text, filed integer, still_open integer, at_l3 integer,
                           on_time_rate numeric, median_days numeric, appeal_rate numeric, mean_rating numeric,
                           built_at timestamptz)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              k constant integer := 5;
              staff uuid := access.current_staff_id();
              regional boolean;
              offices uuid[];
              first_month date;
              last_month date;
            BEGIN
              SELECT coalesce(bool_or(a.role = 'president_office_viewer'), false),
                     array_agg(a.scope_id) FILTER (WHERE a.role = 'office_head')
                INTO regional, offices
                FROM access.role_assignments a
                JOIN access.staff_users s ON s.id = a.staff_user_id
               WHERE a.staff_user_id = staff
                 AND s.status = 'active'
                 AND now() <@ tstzrange(a.valid_from, a.valid_to)
                 AND ((a.role = 'president_office_viewer' AND a.scope_kind = 'region')
                   OR (a.role = 'office_head' AND a.scope_kind = 'office'));

              IF NOT regional AND offices IS NULL THEN
                RAISE EXCEPTION 'only the President''s Office viewer or an office head reads the dashboard' USING ERRCODE = 'insufficient_privilege';
              END IF;

              IF p_from IS NULL OR p_to IS NULL OR p_by IS NULL OR p_by NOT IN ('region', 'office', 'woreda', 'channel') THEN
                RAISE EXCEPTION 'the dashboard needs a from month, a to month and a grouping' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              first_month := date_trunc('month', p_from)::date;
              last_month := date_trunc('month', p_to)::date;
              IF first_month > last_month OR last_month >= first_month + interval '24 months' THEN
                RAISE EXCEPTION 'the dashboard covers 1 to 24 months' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              RETURN QUERY
              WITH months AS (
                SELECT generate_series(first_month, last_month, interval '1 month')::date AS m
              ),
              groups AS (
                SELECT 'region'::text AS g WHERE p_by = 'region'
                UNION ALL
                SELECT o.id::text FROM directory.offices o WHERE p_by = 'office' AND (regional OR o.id = ANY (offices))
                UNION ALL
                SELECT w.id::text FROM directory.woredas w WHERE p_by = 'woreda'
                UNION ALL
                SELECT ch FROM unnest(ARRAY['web', 'app', 'sms', 'telegram', 'assisted', 'paper']) ch WHERE p_by = 'channel'
              ),
              facts AS (
                SELECT f.*,
                       CASE p_by WHEN 'region' THEN 'region' WHEN 'office' THEN f.office_id::text
                                 WHEN 'woreda' THEN f.woreda_id::text ELSE f.channel END AS g
                FROM analytics.case_facts f
                WHERE f.month BETWEEN first_month AND last_month
                  AND (regional OR f.office_id = ANY (offices))
              ),
              cells AS (
                SELECT mo.m, gr.g,
                       count(f.case_key)::integer AS filed,
                       (count(f.case_key) FILTER (WHERE NOT f.closed))::integer AS still_open,
                       (count(f.case_key) FILTER (WHERE f.at_l3))::integer AS at_l3,
                       count(f.on_time) AS timed,
                       avg(f.on_time::integer) AS on_time_rate,
                       count(f.days_to_close) AS closed,
                       percentile_cont(0.5) WITHIN GROUP (ORDER BY f.days_to_close) AS median_days,
                       avg(f.appealed::integer) AS appeal_rate,
                       count(f.rating) AS rated,
                       avg(f.rating) AS mean_rating
                FROM months mo
                CROSS JOIN groups gr
                LEFT JOIN facts f ON f.month = mo.m AND f.g = gr.g
                GROUP BY mo.m, gr.g
              ),
              ranked AS (
                SELECT c.*,
                       count(*) FILTER (WHERE c.filed < k) OVER (PARTITION BY c.m) AS filed_hidden,
                       row_number() OVER (PARTITION BY c.m, c.filed >= k ORDER BY c.filed, c.g) AS filed_rank,
                       count(*) FILTER (WHERE c.still_open < k) OVER (PARTITION BY c.m) AS open_hidden,
                       row_number() OVER (PARTITION BY c.m, c.still_open >= k ORDER BY c.still_open, c.g) AS open_rank,
                       count(*) FILTER (WHERE c.at_l3 < k) OVER (PARTITION BY c.m) AS l3_hidden,
                       row_number() OVER (PARTITION BY c.m, c.at_l3 >= k ORDER BY c.at_l3, c.g) AS l3_rank
                FROM cells c
              )
              SELECT r.m, r.g,
                     CASE WHEN r.filed >= k AND NOT (r.filed_hidden = 1 AND r.filed_rank = 1) THEN r.filed END,
                     CASE WHEN r.still_open >= k AND NOT (r.open_hidden = 1 AND r.open_rank = 1) THEN r.still_open END,
                     CASE WHEN r.at_l3 >= k AND NOT (r.l3_hidden = 1 AND r.l3_rank = 1) THEN r.at_l3 END,
                     CASE WHEN r.timed >= k THEN round(r.on_time_rate, 3) END,
                     CASE WHEN r.closed >= k THEN round(r.median_days::numeric, 1) END,
                     CASE WHEN r.filed >= k THEN round(r.appeal_rate, 3) END,
                     CASE WHEN r.rated >= k THEN round(r.mean_rating, 2) END,
                     (SELECT b.built_at FROM analytics.facts_built b)
              FROM ranked r
              ORDER BY r.m, r.g;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION analytics.dashboard(date, date, text) IS 'C17: counts and rates by month and group, k = 5, for the President''s Office viewer and office heads (Q91).'",
            'REVOKE EXECUTE ON FUNCTION analytics.dashboard(date, date, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION analytics.dashboard(date, date, text) TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION analytics.dashboard(date, date, text)',
            'DROP FUNCTION analytics.refresh_case_facts()',
            'DROP TABLE analytics.facts_built',
            'DROP TABLE analytics.case_facts',
            'DROP TABLE analytics.fact_key',
            'REVOKE USAGE ON SCHEMA analytics FROM gms_staff',
        ]);
    }
};
