<?php

use App\Database\OwnerMigration;

/*
| The public statistics (issue #329; screen-index.md A28; FM-084; Q125).
| Module M8, Lane 1. Part a of A28: the numbers. "You said, we did" and
| the open-data files come later.
|
| citizen.public_statistics(from, to, by, locales), for gms_citizen, reads
| the de-identified analytics.case_facts that the executive dashboard
| uses (C17, Q91): no identity, no text, no exact date.
|
| - Complete months only: a month is shown once the facts were built
|   after it ended, in Addis Ababa. 1 to 24 months; by default the last
|   12 complete ones. Before the first build there is nothing to show.
| - Groups: the region, each woreda, each top-level category (a case
|   counts under the top of its category's tree) or each channel. Cases
|   with no woreda, or no category, have a group of their own ("none"),
|   so no group's count can be found by subtracting the others from the
|   region's.
| - Cases filed: a count under 5 is hidden, zero included. When only one
|   count in a month is hidden, the smallest shown one is hidden too
|   (as on the dashboard).
| - The shares closed, on time and appealed are shown only when at least
|   5 cases have the attribute and at least 5 do not, so a share never
|   says that one, or every one, of a few cases was appealed. The median
|   days to close is shown over at least 5 closed cases; the mean rating
|   over at least 5 ratings.
| - Woreda and category names come in the first locale of the chain with
|   an approved, current translation, else English, with their language.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE FUNCTION citizen.public_statistics(p_from date, p_to date, p_by text, p_locales text[] DEFAULT '{}')
            RETURNS TABLE (month date, group_key text, name text, name_lang text, filed integer, closed_rate numeric,
                           on_time_rate numeric, median_days numeric, appeal_rate numeric, mean_rating numeric,
                           built_at timestamptz)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              k constant integer := 5;
              built timestamptz;
              last_complete date;
              first_month date;
              last_month date;
            BEGIN
              IF p_by IS NULL OR p_by NOT IN ('region', 'woreda', 'category', 'channel') THEN
                RAISE EXCEPTION 'the statistics are grouped by region, woreda, category or channel' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              SELECT b.built_at INTO built FROM analytics.facts_built b;
              IF built IS NULL THEN
                RETURN;
              END IF;

              last_complete := (date_trunc('month', sla.local_day(built)) - interval '1 month')::date;
              last_month := coalesce(date_trunc('month', p_to)::date, last_complete);
              first_month := coalesce(date_trunc('month', p_from)::date, (last_month - interval '11 months')::date);
              IF last_month > last_complete OR first_month > last_month OR last_month >= first_month + interval '24 months' THEN
                RAISE EXCEPTION 'the statistics cover 1 to 24 complete months' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              RETURN QUERY
              WITH RECURSIVE roots(id, root_id) AS (
                SELECT c.id, c.id FROM config.categories c WHERE c.parent_id IS NULL
                UNION ALL
                SELECT c.id, r.root_id FROM config.categories c JOIN roots r ON c.parent_id = r.id
              ),
              months AS (
                SELECT generate_series(first_month, last_month, interval '1 month')::date AS m
              ),
              groups AS (
                SELECT 'region'::text AS g, NULL::text AS gname, NULL::text AS glang WHERE p_by = 'region'
                UNION ALL
                SELECT w.id::text, n.text, n.lang
                FROM directory.woredas w
                CROSS JOIN LATERAL config.translated('directory.woredas', w.id, 'name', w.name, p_locales) n
                WHERE p_by = 'woreda'
                UNION ALL
                SELECT c.id::text, n.text, n.lang
                FROM config.categories c
                CROSS JOIN LATERAL config.translated('config.categories', c.id, 'name', c.name, p_locales) n
                WHERE p_by = 'category' AND c.parent_id IS NULL
                UNION ALL
                SELECT 'none', NULL, NULL WHERE p_by IN ('woreda', 'category')
                UNION ALL
                SELECT ch, NULL, NULL FROM unnest(ARRAY['web', 'app', 'sms', 'telegram', 'assisted', 'paper']) ch WHERE p_by = 'channel'
              ),
              facts AS (
                SELECT f.*,
                       CASE p_by WHEN 'region' THEN 'region'
                                 WHEN 'woreda' THEN coalesce(f.woreda_id::text, 'none')
                                 WHEN 'category' THEN coalesce(r.root_id::text, 'none')
                                 ELSE f.channel END AS g
                FROM analytics.case_facts f
                LEFT JOIN roots r ON r.id = f.category_id
                WHERE f.month BETWEEN first_month AND last_month
              ),
              cells AS (
                SELECT mo.m, gr.g, gr.gname, gr.glang,
                       count(f.case_key)::integer AS filed,
                       count(f.case_key) FILTER (WHERE f.closed) AS closed,
                       count(f.on_time) AS timed,
                       count(f.case_key) FILTER (WHERE f.on_time) AS on_time,
                       percentile_cont(0.5) WITHIN GROUP (ORDER BY f.days_to_close) AS median_days,
                       count(f.case_key) FILTER (WHERE f.appealed) AS appealed,
                       count(f.rating) AS rated,
                       avg(f.rating) AS mean_rating
                FROM months mo
                CROSS JOIN groups gr
                LEFT JOIN facts f ON f.month = mo.m AND f.g = gr.g
                GROUP BY mo.m, gr.g, gr.gname, gr.glang
              ),
              ranked AS (
                SELECT c.*,
                       count(*) FILTER (WHERE c.filed < k) OVER (PARTITION BY c.m) AS hidden,
                       row_number() OVER (PARTITION BY c.m, c.filed >= k ORDER BY c.filed, c.g) AS filed_rank
                FROM cells c
              )
              SELECT r.m, r.g, r.gname, r.glang,
                     CASE WHEN r.filed >= k AND NOT (r.hidden = 1 AND r.filed_rank = 1) THEN r.filed END,
                     CASE WHEN r.closed >= k AND r.filed - r.closed >= k THEN round(r.closed::numeric / r.filed, 3) END,
                     CASE WHEN r.on_time >= k AND r.timed - r.on_time >= k THEN round(r.on_time::numeric / r.timed, 3) END,
                     CASE WHEN r.closed >= k THEN round(r.median_days::numeric, 1) END,
                     CASE WHEN r.appealed >= k AND r.filed - r.appealed >= k THEN round(r.appealed::numeric / r.filed, 3) END,
                     CASE WHEN r.rated >= k THEN round(r.mean_rating, 2) END,
                     built
              FROM ranked r
              ORDER BY r.m, r.g = 'none', r.gname, r.g;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION citizen.public_statistics(date, date, text, text[]) IS 'A28: counts and shares by complete month and group, k = 5 for counts and for both sides of a share (Q125).'",
            'REVOKE EXECUTE ON FUNCTION citizen.public_statistics(date, date, text, text[]) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.public_statistics(date, date, text, text[]) TO gms_citizen',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION citizen.public_statistics(date, date, text, text[])',
        ]);
    }
};
