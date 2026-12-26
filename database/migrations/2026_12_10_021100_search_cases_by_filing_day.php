<?php

use App\Database\OwnerMigration;

/*
| Search by filing day (screen C04; issue #1209; staff-console-map.md §29).
| Module M3, Lane 1.
|
| - cases.search_cases(query, state, office, limit, filed_from, filed_to)
|   replaces the four-argument function of 2026_12_10_007600: the same
|   search, as the caller, with two more optional filters, the first and
|   the last day the case was filed, Addis Ababa days, both included. A
|   first day after the last is refused (22023). Both default to NULL, so
|   a call with four arguments searches as before.
| - down() drops it and puts back the four-argument function.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION cases.search_cases(text, text, uuid, integer)',
            <<<'SQL'
            CREATE FUNCTION cases.search_cases(p_query text, p_state text, p_office_id uuid, p_limit integer,
                                               p_filed_from date DEFAULT NULL, p_filed_to date DEFAULT NULL)
            RETURNS TABLE (id uuid, reference text, state text, lead_office_id uuid, created_at timestamptz, matched text, rank real)
            LANGUAGE plpgsql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              typed text := btrim(p_query);
              plain text;
              folded text;
            BEGIN
              IF typed IS NULL OR char_length(typed) NOT BETWEEN 2 AND 200 THEN
                RAISE EXCEPTION 'a search is 2 to 200 characters' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF p_limit IS NULL OR p_limit NOT BETWEEN 1 AND 100 THEN
                RAISE EXCEPTION 'a search returns 1 to 100 cases' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF p_filed_from IS NOT NULL AND p_filed_to IS NOT NULL AND p_filed_from > p_filed_to THEN
                RAISE EXCEPTION 'the first filing day is after the last' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              plain := cases.search_fold(typed, NULL);
              folded := cases.search_fold(typed, 'am');

              RETURN QUERY
              SELECT f.id, f.reference, f.state, f.lead_office_id, f.created_at, f.matched, f.rank
              FROM (
                SELECT c.id, c.reference, c.state, c.lead_office_id, c.created_at,
                       CASE WHEN c.reference = upper(typed) THEN 'reference' ELSE 'description' END AS matched,
                       CASE WHEN c.reference = upper(typed) THEN 3::real
                            ELSE ts_rank(to_tsvector('simple', c.description_search), plainto_tsquery('simple', q.term))
                                 + public.word_similarity(q.term, c.description_search)
                       END AS rank
                FROM cases.cases c
                CROSS JOIN LATERAL (SELECT CASE WHEN c.description_language = 'am' THEN folded ELSE plain END AS term) q
                WHERE (p_state IS NULL OR c.state = p_state)
                  AND (p_office_id IS NULL OR c.lead_office_id = p_office_id)
                  AND (p_filed_from IS NULL OR c.created_at >= (p_filed_from::timestamp AT TIME ZONE 'Africa/Addis_Ababa'))
                  AND (p_filed_to IS NULL OR c.created_at < ((p_filed_to + 1)::timestamp AT TIME ZONE 'Africa/Addis_Ababa'))
                  AND (c.reference = upper(typed)
                    OR (c.description_language = 'am' AND (
                          to_tsvector('simple', c.description_search) @@ plainto_tsquery('simple', folded)
                          OR c.description_search LIKE '%' || replace(replace(replace(folded, '\', '\\'), '%', '\%'), '_', '\_') || '%'
                          OR folded OPERATOR(public.<%) c.description_search))
                    OR to_tsvector('simple', c.description_search) @@ plainto_tsquery('simple', plain)
                    OR c.description_search LIKE '%' || replace(replace(replace(plain, '\', '\\'), '%', '\%'), '_', '\_') || '%'
                    OR plain OPERATOR(public.<%) c.description_search)
              ) f
              ORDER BY f.rank DESC, f.created_at DESC, f.id DESC
              LIMIT p_limit;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION cases.search_cases(text, text, uuid, integer, date, date) IS 'C04: cases by reference or description words, as the caller may see them, by state, lead office and filing days (Q89; issue #1209).'",
            'REVOKE EXECUTE ON FUNCTION cases.search_cases(text, text, uuid, integer, date, date) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.search_cases(text, text, uuid, integer, date, date) TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION cases.search_cases(text, text, uuid, integer, date, date)',
            <<<'SQL'
            CREATE FUNCTION cases.search_cases(p_query text, p_state text, p_office_id uuid, p_limit integer)
            RETURNS TABLE (id uuid, reference text, state text, lead_office_id uuid, created_at timestamptz, matched text, rank real)
            LANGUAGE plpgsql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              typed text := btrim(p_query);
              plain text;
              folded text;
            BEGIN
              IF typed IS NULL OR char_length(typed) NOT BETWEEN 2 AND 200 THEN
                RAISE EXCEPTION 'a search is 2 to 200 characters' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF p_limit IS NULL OR p_limit NOT BETWEEN 1 AND 100 THEN
                RAISE EXCEPTION 'a search returns 1 to 100 cases' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              plain := cases.search_fold(typed, NULL);
              folded := cases.search_fold(typed, 'am');

              RETURN QUERY
              SELECT f.id, f.reference, f.state, f.lead_office_id, f.created_at, f.matched, f.rank
              FROM (
                SELECT c.id, c.reference, c.state, c.lead_office_id, c.created_at,
                       CASE WHEN c.reference = upper(typed) THEN 'reference' ELSE 'description' END AS matched,
                       CASE WHEN c.reference = upper(typed) THEN 3::real
                            ELSE ts_rank(to_tsvector('simple', c.description_search), plainto_tsquery('simple', q.term))
                                 + public.word_similarity(q.term, c.description_search)
                       END AS rank
                FROM cases.cases c
                CROSS JOIN LATERAL (SELECT CASE WHEN c.description_language = 'am' THEN folded ELSE plain END AS term) q
                WHERE (p_state IS NULL OR c.state = p_state)
                  AND (p_office_id IS NULL OR c.lead_office_id = p_office_id)
                  AND (c.reference = upper(typed)
                    OR (c.description_language = 'am' AND (
                          to_tsvector('simple', c.description_search) @@ plainto_tsquery('simple', folded)
                          OR c.description_search LIKE '%' || replace(replace(replace(folded, '\', '\\'), '%', '\%'), '_', '\_') || '%'
                          OR folded OPERATOR(public.<%) c.description_search))
                    OR to_tsvector('simple', c.description_search) @@ plainto_tsquery('simple', plain)
                    OR c.description_search LIKE '%' || replace(replace(replace(plain, '\', '\\'), '%', '\%'), '_', '\_') || '%'
                    OR plain OPERATOR(public.<%) c.description_search)
              ) f
              ORDER BY f.rank DESC, f.created_at DESC, f.id DESC
              LIMIT p_limit;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION cases.search_cases(text, text, uuid, integer) IS 'C04: cases by reference or description words, as the caller may see them (Q89).'",
            'REVOKE EXECUTE ON FUNCTION cases.search_cases(text, text, uuid, integer) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.search_cases(text, text, uuid, integer) TO gms_staff',
        ]);
    }
};
