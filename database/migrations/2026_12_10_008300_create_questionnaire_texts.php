<?php

use App\Database\OwnerMigration;

/*
| Questionnaires, part b: translated texts (issue #258; staff-console-map.md
| D04; screen-index.md A08; i18n.md §3.1; Q96). Module M11, Lane 1.
|
| - Each version's texts are addressed by a key: "<field>.label",
|   "<field>.help" and "<field>.option.<option>". config.questionnaire_english
|   gives the English of a key from the version's schema.
| - config.questionnaire_texts: one translation per version, key and
|   language (har, om, am), kept with the English it was made from. A
|   translator or language reviewer for the language drafts it; a different
|   reviewer for the language approves it, through the functions below,
|   which put each step on the audit chain. The same flow as reference
|   translations (issue #100). Harari text comes from human translators.
| - A draft version's English can still change, so a translation shows only
|   while its English is current.
| - citizen.questionnaire_texts(version, locales): the approved, current
|   texts of a published or retired version, each in the first language of
|   the chain that has one. config.questionnaire_text_states(version,
|   locale): every key with its English and whether its translation is
|   approved, draft, stale or missing.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            // Every translatable text of a version, with its English.
            <<<'SQL'
            CREATE FUNCTION config.questionnaire_text_keys(p_version uuid)
            RETURNS TABLE (text_key text, english text, ord integer)
            LANGUAGE sql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT k.text_key, k.english, k.ord
              FROM config.questionnaire_versions v
              CROSS JOIN LATERAL jsonb_array_elements(v.schema -> 'fields') WITH ORDINALITY AS f(field, n)
              CROSS JOIN LATERAL (
                SELECT (f.field ->> 'key') || '.label', f.field ->> 'label', (f.n * 100)::integer
                UNION ALL
                SELECT (f.field ->> 'key') || '.help', f.field ->> 'help', (f.n * 100 + 1)::integer
                WHERE f.field -> 'help' IS NOT NULL
                UNION ALL
                SELECT (f.field ->> 'key') || '.option.' || (o.opt ->> 'key'), o.opt ->> 'label', (f.n * 100 + 1 + o.m)::integer
                FROM jsonb_array_elements(coalesce(f.field -> 'options', '[]')) WITH ORDINALITY AS o(opt, m)
              ) AS k(text_key, english, ord)
              WHERE v.id = p_version
            $$
            SQL,
            "COMMENT ON FUNCTION config.questionnaire_text_keys(uuid) IS 'D04: every translatable text of a version (<field>.label, <field>.help, <field>.option.<option>) with its English, in form order (Q96).'",
            'REVOKE EXECUTE ON FUNCTION config.questionnaire_text_keys(uuid) FROM PUBLIC',

            <<<'SQL'
            CREATE TABLE config.questionnaire_texts (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                version_id uuid NOT NULL REFERENCES config.questionnaire_versions (id),
                text_key text NOT NULL CHECK (text_key ~ '^[a-z][a-z0-9_]{0,39}\.(label|help|option\.[a-z][a-z0-9_]{0,39})$'),
                locale text NOT NULL CHECK (locale IN ('har', 'om', 'am')),
                text text NOT NULL CHECK (text = btrim(text) AND char_length(text) BETWEEN 1 AND 500),
                source_text text NOT NULL,
                status text NOT NULL CHECK (status IN ('draft', 'approved')),
                translated_by uuid NOT NULL REFERENCES access.staff_users (id),
                approved_by uuid REFERENCES access.staff_users (id),
                approved_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                UNIQUE (version_id, text_key, locale),
                CONSTRAINT questionnaire_texts_second_person CHECK (approved_by IS NULL OR approved_by <> translated_by),
                CONSTRAINT questionnaire_texts_approval_complete CHECK (
                  (status = 'approved') = (approved_by IS NOT NULL) AND (approved_by IS NULL) = (approved_at IS NULL))
            )
            SQL,
            "COMMENT ON COLUMN config.questionnaire_texts.source_text IS 'The English this was made from; shown only while it is current (Q96).'",
            'ALTER TABLE config.questionnaire_texts ENABLE ROW LEVEL SECURITY',
            'CREATE POLICY everyone_reads ON config.questionnaire_texts FOR SELECT TO gms_staff, gms_worker USING (true)',
            'GRANT SELECT ON config.questionnaire_texts TO gms_staff, gms_worker',

            <<<'SQL'
            CREATE FUNCTION config.edit_questionnaire_text(p_version uuid, p_key text, p_locale text, p_text text, p_source_ip inet)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              actor_role text;
              english text;
              t config.questionnaire_texts;
            BEGIN
              IF p_locale IS NULL OR p_locale NOT IN ('har', 'om', 'am') THEN
                RAISE EXCEPTION 'translations are for har, om or am; English is in the schema' USING ERRCODE = '22023';
              END IF;
              IF actor IS NOT NULL AND config.staff_acts_for_locale('translator', p_locale) THEN
                actor_role := 'translator';
              ELSIF actor IS NOT NULL AND config.staff_acts_for_locale('language_reviewer', p_locale) THEN
                actor_role := 'language_reviewer';
              ELSE
                RAISE EXCEPTION 'only a translator or language reviewer for % edits its texts', p_locale USING ERRCODE = '42501';
              END IF;

              SELECT k.english INTO english FROM config.questionnaire_text_keys(p_version) k WHERE k.text_key = p_key;
              IF english IS NULL THEN
                RAISE EXCEPTION 'no such questionnaire version or text' USING ERRCODE = 'P0002';
              END IF;

              SELECT * INTO t FROM config.questionnaire_texts
              WHERE version_id = p_version AND text_key = p_key AND locale = p_locale FOR UPDATE;
              IF FOUND AND t.text = btrim(p_text) AND t.source_text = english THEN
                RETURN t.id;
              END IF;

              INSERT INTO config.questionnaire_texts AS q (version_id, text_key, locale, text, source_text, status, translated_by)
              VALUES (p_version, p_key, p_locale, btrim(p_text), english, 'draft', actor)
              ON CONFLICT (version_id, text_key, locale) DO UPDATE
                SET text = excluded.text, source_text = excluded.source_text, status = 'draft',
                    translated_by = excluded.translated_by, approved_by = NULL, approved_at = NULL, updated_at = now()
              RETURNING * INTO t;

              PERFORM audit.append('staff', actor, actor_role, 'translation.questionnaire_edited', NULL,
                'config.questionnaire_texts:' || t.id::text,
                jsonb_build_object('version_id', p_version, 'key', p_key, 'locale', p_locale), p_source_ip);
              RETURN t.id;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION config.edit_questionnaire_text(uuid, text, text, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION config.edit_questionnaire_text(uuid, text, text, text, inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION config.approve_questionnaire_text(p_version uuid, p_key text, p_locale text, p_source_ip inet)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              t config.questionnaire_texts;
            BEGIN
              IF actor IS NULL OR p_locale IS NULL OR NOT config.staff_acts_for_locale('language_reviewer', p_locale) THEN
                RAISE EXCEPTION 'only a language reviewer for % approves its texts', coalesce(p_locale, '?') USING ERRCODE = '42501';
              END IF;
              SELECT * INTO t FROM config.questionnaire_texts
              WHERE version_id = p_version AND text_key = p_key AND locale = p_locale FOR UPDATE;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no % translation of this text', p_locale USING ERRCODE = 'P0002';
              END IF;
              IF t.translated_by = actor THEN
                RAISE EXCEPTION 'a reviewer cannot approve their own text' USING ERRCODE = '42501';
              END IF;
              IF t.status = 'approved' THEN
                RETURN t.id;
              END IF;
              IF (SELECT k.english FROM config.questionnaire_text_keys(p_version) k WHERE k.text_key = p_key) IS DISTINCT FROM t.source_text THEN
                RAISE EXCEPTION 'the English changed after this draft; it must be checked again first' USING ERRCODE = '22023';
              END IF;

              UPDATE config.questionnaire_texts SET status = 'approved', approved_by = actor, approved_at = now(), updated_at = now()
              WHERE id = t.id;

              PERFORM audit.append('staff', actor, 'language_reviewer', 'translation.questionnaire_approved', NULL,
                'config.questionnaire_texts:' || t.id::text,
                jsonb_build_object('version_id', p_version, 'key', p_key, 'locale', p_locale), p_source_ip);
              RETURN t.id;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION config.approve_questionnaire_text(uuid, text, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION config.approve_questionnaire_text(uuid, text, text, inet) TO gms_staff',

            // For the D04 translation view: every key of a version in one language.
            <<<'SQL'
            CREATE FUNCTION config.questionnaire_text_states(p_version uuid, p_locale text)
            RETURNS TABLE (text_key text, english text, text text, state text)
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT k.text_key, k.english, t.text,
                     CASE WHEN t.id IS NULL THEN 'missing'
                          WHEN t.source_text IS DISTINCT FROM k.english THEN 'stale'
                          ELSE t.status END
              FROM config.questionnaire_text_keys(p_version) k
              LEFT JOIN config.questionnaire_texts t
                ON t.version_id = p_version AND t.text_key = k.text_key AND t.locale = p_locale
              ORDER BY k.ord
            $$
            SQL,
            "COMMENT ON FUNCTION config.questionnaire_text_states(uuid, text) IS 'D04: each text of a version with its English and whether its translation is approved, draft, stale or missing (Q96).'",
            'REVOKE EXECUTE ON FUNCTION config.questionnaire_text_states(uuid, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION config.questionnaire_text_states(uuid, text) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION citizen.questionnaire_texts(p_version uuid, p_locales text[] DEFAULT '{}')
            RETURNS TABLE (text_key text, text text, lang text)
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT DISTINCT ON (k.text_key) k.text_key, t.text, t.locale
              FROM config.questionnaire_versions v
              CROSS JOIN LATERAL config.questionnaire_text_keys(v.id) k
              JOIN config.questionnaire_texts t
                ON t.version_id = v.id AND t.text_key = k.text_key AND t.status = 'approved'
               AND t.source_text = k.english AND t.locale = ANY (p_locales)
              WHERE v.id = p_version AND v.status <> 'draft'
              ORDER BY k.text_key, array_position(p_locales, t.locale)
            $$
            SQL,
            "COMMENT ON FUNCTION citizen.questionnaire_texts(uuid, text[]) IS 'D04/A08: the approved, current translations of a published or retired version, each in the first language of the chain that has one (Q96).'",
            'REVOKE EXECUTE ON FUNCTION citizen.questionnaire_texts(uuid, text[]) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.questionnaire_texts(uuid, text[]) TO gms_citizen',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION citizen.questionnaire_texts(uuid, text[])',
            'DROP FUNCTION config.questionnaire_text_states(uuid, text)',
            'DROP FUNCTION config.approve_questionnaire_text(uuid, text, text, inet)',
            'DROP FUNCTION config.edit_questionnaire_text(uuid, text, text, text, inet)',
            'DROP TABLE config.questionnaire_texts',
            'DROP FUNCTION config.questionnaire_text_keys(uuid)',
        ]);
    }
};
