<?php

use App\Database\OwnerMigration;

/*
| Staff case search (issue #242; staff-console-map.md C04; data-model.md
| §7; ADR-0005; Q89). Module M3, Lane 1.
|
| - cases.search_fold(text, language): the text as search sees it. NFC,
|   lower case and, for Amharic only, the homophone letters folded in all
|   seven orders (ሐ/ኀ/ኸ → ሀ, ሠ → ሰ, ዐ → አ, ፀ → ጸ). Harari is not folded
|   until the translators answer Q19. IMMUTABLE: changing it means
|   rebuilding the column.
| - cases.cases.description_search, a stored generated column, with a
|   full-text index (simple, no stemming) and a trigram index for parts
|   of words. pg_trgm is the extension data-model.md §1 and ADR-0005 name.
| - cases.search_cases(query, state, office, limit), for gms_staff: the
|   cases whose reference is the query, or whose description holds its
|   words, a part of a word or a near spelling; the best first (the
|   reference, ranked 3, above any text: ts_rank plus word similarity,
|   each at most 1), then the newest. It runs
|   as the caller, so the table's policy hides every case the person may
|   not see, the excluded ones too: no hit and no count.
*/

return new class extends OwnerMigration
{
    /** The Amharic homophone letters, seven orders each, and the letter each folds to (data-model.md §7). */
    private const AMHARIC_FROM = 'ሐሑሒሓሔሕሖኀኁኂኃኄኅኆኸኹኺኻኼኽኾሠሡሢሣሤሥሦዐዑዒዓዔዕዖፀፁፂፃፄፅፆ';

    private const AMHARIC_TO = 'ሀሁሂሃሄህሆሀሁሂሃሄህሆሀሁሂሃሄህሆሰሱሲሳሴስሶአኡኢኣኤእኦጸጹጺጻጼጽጾ';

    public function up(): void
    {
        $this->asOwner();
        $from = self::AMHARIC_FROM;
        $to = self::AMHARIC_TO;

        $this->run([
            'CREATE EXTENSION IF NOT EXISTS pg_trgm WITH SCHEMA public',

            <<<SQL
            CREATE FUNCTION cases.search_fold(p_text text, p_language text) RETURNS text
            LANGUAGE sql IMMUTABLE PARALLEL SAFE
            SET search_path = pg_catalog, pg_temp
            AS \$\$
              SELECT CASE WHEN p_language = 'am'
                THEN translate(lower(normalize(p_text, NFC)), '{$from}', '{$to}')
                ELSE lower(normalize(p_text, NFC))
              END
            \$\$
            SQL,
            "COMMENT ON FUNCTION cases.search_fold(text, text) IS 'C04: text as search compares it; Amharic homophones folded, Harari not (Q19, Q89).'",
            'GRANT EXECUTE ON FUNCTION cases.search_fold(text, text) TO gms_staff',

            'ALTER TABLE cases.cases ADD COLUMN description_search text
                GENERATED ALWAYS AS (cases.search_fold(description, description_language)) STORED',
            "CREATE INDEX cases_description_search_words ON cases.cases USING gin (to_tsvector('simple', description_search))",
            'CREATE INDEX cases_description_search_parts ON cases.cases USING gin (description_search public.gin_trgm_ops)',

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
                    OR (c.description_language <> 'am' AND (
                          to_tsvector('simple', c.description_search) @@ plainto_tsquery('simple', plain)
                          OR c.description_search LIKE '%' || replace(replace(replace(plain, '\', '\\'), '%', '\%'), '_', '\_') || '%'
                          OR plain OPERATOR(public.<%) c.description_search)))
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

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION cases.search_cases(text, text, uuid, integer)',
            'DROP INDEX cases.cases_description_search_parts',
            'DROP INDEX cases.cases_description_search_words',
            'ALTER TABLE cases.cases DROP COLUMN description_search',
            'DROP FUNCTION cases.search_fold(text, text)',
            'DROP EXTENSION IF EXISTS pg_trgm',
        ]);
    }
};
