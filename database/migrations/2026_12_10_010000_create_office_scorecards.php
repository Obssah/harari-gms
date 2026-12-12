<?php

use App\Database\OwnerMigration;

/*
| Office scorecards (issue #311; staff-console-map.md C18; screen-index.md
| C18; Q116). Module M8, Lane 1.
|
| - analytics.case_facts gains appeal_upheld: whether an appeal on the case
|   was upheld, so the office's resolution was overturned. The nightly
|   rebuild fills it.
| - analytics.office_scorecards(from, to), for the President's Office
|   viewer (every office) and an office head (their offices): one row per
|   office over 1 to 12 months, with the cases filed and still open, the
|   on-time rate, mean rating, appeal rate and overturn rate, and the
|   office's corrective actions (C16b).
| - The case figures follow the C17 rules (Q91): a count under 5 is hidden,
|   zero included; when only one office's count would be hidden, the
|   smallest shown one is hidden too; a rate is shown only over at least 5
|   cases. Corrective actions describe an office's work, not people, so
|   their counts are shown as they are.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            'ALTER TABLE analytics.case_facts ADD COLUMN appeal_upheld boolean NOT NULL DEFAULT false',
            'ALTER TABLE analytics.case_facts ADD CONSTRAINT case_facts_upheld_when_appealed CHECK (appealed OR NOT appeal_upheld)',
            <<<'SQL'
            CREATE OR REPLACE FUNCTION analytics.refresh_case_facts() RETURNS integer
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
                                                closed, days_to_close, on_time, appealed, appeal_upheld, rating, at_l3)
              SELECT encode(sha256(key || uuid_send(c.id)), 'hex'),
                     date_trunc('month', c.created_at AT TIME ZONE 'Africa/Addis_Ababa')::date,
                     c.woreda_id, c.lead_office_id, c.category_id, c.channel, c.state,
                     c.state = 'closed',
                     CASE WHEN c.state = 'closed' THEN floor(extract(epoch FROM c.closed_at - c.created_at) / 86400)::integer END,
                     clock.met_original,
                     c.appeal_count > 0,
                     EXISTS (SELECT 1 FROM cases.appeals ap WHERE ap.case_id = c.id AND ap.decision = 'upheld'),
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

            <<<'SQL'
            CREATE FUNCTION analytics.office_scorecards(p_from date, p_to date)
            RETURNS TABLE (office_id uuid, office_name text, office_active boolean,
                           filed integer, still_open integer, on_time_rate numeric, mean_rating numeric,
                           appeal_rate numeric, overturn_rate numeric,
                           actions_open integer, actions_overdue integer, actions_done integer,
                           actions_done_late integer, actions_dropped integer, built_at timestamptz)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            #variable_conflict use_column
            DECLARE
              k constant integer := 5;
              staff uuid := access.current_staff_id();
              regional boolean;
              offices uuid[];
              first_month date;
              last_month date;
              today date := (now() AT TIME ZONE 'Africa/Addis_Ababa')::date;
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
                RAISE EXCEPTION 'only the President''s Office viewer or an office head reads the scorecards' USING ERRCODE = 'insufficient_privilege';
              END IF;

              IF p_from IS NULL OR p_to IS NULL THEN
                RAISE EXCEPTION 'the scorecards need a from month and a to month' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              first_month := date_trunc('month', p_from)::date;
              last_month := date_trunc('month', p_to)::date;
              IF first_month > last_month OR last_month >= first_month + interval '12 months' THEN
                RAISE EXCEPTION 'the scorecards cover 1 to 12 months' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              RETURN QUERY
              WITH cells AS (
                SELECT o.id, o.name, o.active,
                       count(f.case_key)::integer AS filed,
                       (count(f.case_key) FILTER (WHERE NOT f.closed))::integer AS still_open,
                       count(f.on_time) AS timed,
                       avg(f.on_time::integer) AS on_time_rate,
                       count(f.rating) AS rated,
                       avg(f.rating) AS mean_rating,
                       avg(f.appealed::integer) AS appeal_rate,
                       count(f.case_key) FILTER (WHERE f.appealed) AS appealed,
                       avg(f.appeal_upheld::integer) FILTER (WHERE f.appealed) AS overturn_rate
                FROM directory.offices o
                LEFT JOIN analytics.case_facts f ON f.office_id = o.id AND f.month BETWEEN first_month AND last_month
                WHERE regional OR o.id = ANY (offices)
                GROUP BY o.id, o.name, o.active
              ),
              ranked AS (
                SELECT c.*,
                       count(*) FILTER (WHERE c.filed < k) OVER () AS filed_hidden,
                       row_number() OVER (PARTITION BY c.filed >= k ORDER BY c.filed, c.id) AS filed_rank,
                       count(*) FILTER (WHERE c.still_open < k) OVER () AS open_hidden,
                       row_number() OVER (PARTITION BY c.still_open >= k ORDER BY c.still_open, c.id) AS open_rank
                FROM cells c
              ),
              actions AS (
                SELECT a.office_id,
                       (count(*) FILTER (WHERE a.status = 'open'))::integer AS open,
                       (count(*) FILTER (WHERE a.status = 'open' AND a.due_on < today))::integer AS overdue,
                       (count(*) FILTER (WHERE a.status = 'done' AND x.closed_on BETWEEN first_month AND x.period_end))::integer AS done,
                       (count(*) FILTER (WHERE a.status = 'done' AND x.closed_on BETWEEN first_month AND x.period_end
                                          AND x.closed_on > a.due_on))::integer AS done_late,
                       (count(*) FILTER (WHERE a.status = 'dropped' AND x.closed_on BETWEEN first_month AND x.period_end))::integer AS dropped
                FROM cases.corrective_actions a
                CROSS JOIN LATERAL (
                  SELECT (a.closed_at AT TIME ZONE 'Africa/Addis_Ababa')::date AS closed_on,
                         (last_month + interval '1 month - 1 day')::date AS period_end) x
                GROUP BY a.office_id
              )
              SELECT r.id, r.name, r.active,
                     CASE WHEN r.filed >= k AND NOT (r.filed_hidden = 1 AND r.filed_rank = 1) THEN r.filed END,
                     CASE WHEN r.still_open >= k AND NOT (r.open_hidden = 1 AND r.open_rank = 1) THEN r.still_open END,
                     CASE WHEN r.timed >= k THEN round(r.on_time_rate, 3) END,
                     CASE WHEN r.rated >= k THEN round(r.mean_rating, 2) END,
                     CASE WHEN r.filed >= k THEN round(r.appeal_rate, 3) END,
                     CASE WHEN r.appealed >= k THEN round(r.overturn_rate, 3) END,
                     coalesce(ac.open, 0), coalesce(ac.overdue, 0), coalesce(ac.done, 0),
                     coalesce(ac.done_late, 0), coalesce(ac.dropped, 0),
                     (SELECT b.built_at FROM analytics.facts_built b)
              FROM ranked r
              LEFT JOIN actions ac ON ac.office_id = r.id
              ORDER BY r.name, r.id;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION analytics.office_scorecards(date, date) IS 'C18: per office over 1 to 12 months, case figures with k = 5 and the office''s corrective actions, for the President''s Office viewer and office heads (Q116).'",
            'REVOKE EXECUTE ON FUNCTION analytics.office_scorecards(date, date) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION analytics.office_scorecards(date, date) TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION analytics.office_scorecards(date, date)',
            <<<'SQL'
            CREATE OR REPLACE FUNCTION analytics.refresh_case_facts() RETURNS integer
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
            'ALTER TABLE analytics.case_facts DROP COLUMN appeal_upheld',
        ]);
    }
};
