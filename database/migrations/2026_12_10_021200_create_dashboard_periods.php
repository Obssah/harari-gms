<?php

use App\Database\OwnerMigration;

/*
| The executive dashboard's periods (screen C17; issue #1215;
| staff-console-map.md §31; Q91). Module M8, Lane 1.
|
| - analytics.dashboard_period(from, to, by), for the President's Office
|   viewer (the whole region) and an office head (their offices), as
|   analytics.dashboard: for 1 to 12 whole months and per group (the
|   region, each office, each woreda or each channel), the cases filed and
|   still open, and the on-time rate, appeal rate and mean rating, over the
|   whole period. k = 5 as in analytics.dashboard, and more: a figure is
|   hidden whenever the same figure of one of its months is hidden there,
|   so the period never gives away a hidden month by subtraction; and when
|   only one count in the period's column would be hidden, the smallest
|   shown one is hidden too.
| - analytics.repeat_issue_offices(from, to), for the same people: each
|   office (theirs, for an office head) with at least 5 cases filed in the
|   period whose current root cause (the newest tag) is the same, with that
|   root cause and the count. Fewer than 5 gives no row. Merged duplicates
|   are left out, as in the facts.
| - down() drops both.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE FUNCTION analytics.dashboard_period(p_from date, p_to date, p_by text)
            RETURNS TABLE (group_key text, filed integer, still_open integer,
                           on_time_rate numeric, appeal_rate numeric, mean_rating numeric, built_at timestamptz)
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
              IF first_month > last_month OR last_month >= first_month + interval '12 months' THEN
                RAISE EXCEPTION 'a period is 1 to 12 months' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              RETURN QUERY
              WITH monthly AS (
                SELECT d.group_key AS g,
                       bool_or(d.filed IS NULL) AS filed_hidden,
                       bool_or(d.still_open IS NULL) AS open_hidden,
                       bool_or(d.on_time_rate IS NULL) AS on_time_hidden,
                       bool_or(d.appeal_rate IS NULL) AS appeal_hidden,
                       bool_or(d.mean_rating IS NULL) AS rating_hidden
                FROM analytics.dashboard(first_month, last_month, p_by) d
                GROUP BY d.group_key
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
                SELECT m.g, m.filed_hidden, m.open_hidden, m.on_time_hidden, m.appeal_hidden, m.rating_hidden,
                       count(f.case_key)::integer AS filed,
                       (count(f.case_key) FILTER (WHERE NOT f.closed))::integer AS still_open,
                       count(f.on_time) AS timed,
                       avg(f.on_time::integer) AS on_time_rate,
                       avg(f.appealed::integer) AS appeal_rate,
                       count(f.rating) AS rated,
                       avg(f.rating) AS mean_rating
                FROM monthly m
                LEFT JOIN facts f ON f.g = m.g
                GROUP BY m.g, m.filed_hidden, m.open_hidden, m.on_time_hidden, m.appeal_hidden, m.rating_hidden
              ),
              shown AS (
                SELECT c.*,
                       c.filed >= k AND NOT c.filed_hidden AS filed_ok,
                       c.still_open >= k AND NOT c.open_hidden AS open_ok
                FROM cells c
              ),
              ranked AS (
                SELECT s.*,
                       count(*) FILTER (WHERE NOT s.filed_ok) OVER () AS filed_hidden_n,
                       row_number() OVER (PARTITION BY s.filed_ok ORDER BY s.filed, s.g) AS filed_rank,
                       count(*) FILTER (WHERE NOT s.open_ok) OVER () AS open_hidden_n,
                       row_number() OVER (PARTITION BY s.open_ok ORDER BY s.still_open, s.g) AS open_rank
                FROM shown s
              )
              SELECT r.g,
                     CASE WHEN r.filed_ok AND NOT (r.filed_hidden_n = 1 AND r.filed_rank = 1) THEN r.filed END,
                     CASE WHEN r.open_ok AND NOT (r.open_hidden_n = 1 AND r.open_rank = 1) THEN r.still_open END,
                     CASE WHEN r.timed >= k AND NOT r.on_time_hidden THEN round(r.on_time_rate, 3) END,
                     CASE WHEN r.filed >= k AND NOT r.appeal_hidden THEN round(r.appeal_rate, 3) END,
                     CASE WHEN r.rated >= k AND NOT r.rating_hidden THEN round(r.mean_rating, 2) END,
                     (SELECT b.built_at FROM analytics.facts_built b)
              FROM ranked r
              ORDER BY r.g;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION analytics.dashboard_period(date, date, text) IS 'C17: counts and rates over 1 to 12 months by group, k = 5, hidden whenever one of the months is (Q91; issue #1215).'",
            'REVOKE EXECUTE ON FUNCTION analytics.dashboard_period(date, date, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION analytics.dashboard_period(date, date, text) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION analytics.repeat_issue_offices(p_from date, p_to date)
            RETURNS TABLE (office_id uuid, office_name text, root_cause_code text, root_cause_label text, cases integer)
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

              IF p_from IS NULL OR p_to IS NULL THEN
                RAISE EXCEPTION 'the repeat issues need a from month and a to month' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              first_month := date_trunc('month', p_from)::date;
              last_month := date_trunc('month', p_to)::date;
              IF first_month > last_month OR last_month >= first_month + interval '12 months' THEN
                RAISE EXCEPTION 'a period is 1 to 12 months' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              RETURN QUERY
              SELECT o.id, o.name, r.code, r.label, count(*)::integer
              FROM cases.cases c
              JOIN LATERAL (SELECT t.code FROM cases.root_cause_tags t WHERE t.case_id = c.id
                            ORDER BY t.tagged_at DESC, t.id DESC LIMIT 1) l ON true
              JOIN config.root_causes r ON r.code = l.code
              JOIN directory.offices o ON o.id = c.lead_office_id
              WHERE c.closure_reason IS DISTINCT FROM 'merged'
                AND c.created_at >= (first_month::timestamp AT TIME ZONE 'Africa/Addis_Ababa')
                AND c.created_at < ((last_month + interval '1 month')::timestamp AT TIME ZONE 'Africa/Addis_Ababa')
                AND (regional OR c.lead_office_id = ANY (offices))
              GROUP BY o.id, o.name, r.code, r.label
              HAVING count(*) >= k
              ORDER BY count(*) DESC, o.name, r.label;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION analytics.repeat_issue_offices(date, date) IS 'C17: offices with at least 5 cases of one current root cause filed in 1 to 12 months (issue #1215).'",
            'REVOKE EXECUTE ON FUNCTION analytics.repeat_issue_offices(date, date) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION analytics.repeat_issue_offices(date, date) TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION analytics.repeat_issue_offices(date, date)',
            'DROP FUNCTION analytics.dashboard_period(date, date, text)',
        ]);
    }
};
