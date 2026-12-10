<?php

use App\Database\OwnerMigration;

/*
| Translations of reference data (issue #100; data-model.md §3.6;
| i18n.md §3.1). Module M11, Lane 2.
|
| - config.reference_translations: one table for every translated field of
|   reference data. The English stays on the row it belongs to; this holds
|   har, om and am. The fields that can be translated are an allow-list
|   (config.reference_fields), and a trigger checks the row exists. The
|   directory comes first; categories, holidays and reason codes join the
|   list as their tables land.
| - The same rules as UI strings (#92): a translator or language reviewer
|   for the locale drafts, every change is a draft, a different language
|   reviewer for the locale approves (a CHECK holds that too), and each
|   string records the English it was made from. Every change writes an
|   audit event.
| - The citizen site: citizen.geography() and citizen.referral_destinations()
|   now take the locale's fallback chain (Locales::fallbackChain()) and give
|   each name in the first locale with an approved, current translation,
|   else in English, together with the language it is in. A translation of
|   English that has changed since (a renamed office) is not shown.
*/

return new class extends OwnerMigration
{
    /** Table → fields that can be translated. */
    private const FIELDS = [
        'directory.woredas' => ['name'],
        'directory.kebeles' => ['name'],
        'directory.offices' => ['name'],
        'directory.units' => ['name'],
        'directory.positions' => ['title'],
        'directory.referral_destinations' => ['name', 'hours'],
    ];

    public function up(): void
    {
        $this->asOwner();

        $pairs = [];
        foreach (self::FIELDS as $table => $fields) {
            foreach ($fields as $field) {
                $pairs[] = "('{$table}', '{$field}')";
            }
        }
        $pairs = implode(', ', $pairs);

        $this->run([
            <<<SQL
            CREATE FUNCTION config.reference_fields() RETURNS TABLE (entity_table text, field text)
            LANGUAGE sql IMMUTABLE
            SET search_path = pg_catalog, pg_temp
            AS \$\$ VALUES {$pairs} \$\$
            SQL,

            <<<SQL
            CREATE TABLE config.reference_translations (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                entity_table text NOT NULL,
                entity_id uuid NOT NULL,
                field text NOT NULL,
                locale text NOT NULL CHECK (locale IN ('har', 'om', 'am')),
                text text NOT NULL CHECK (text = btrim(text) AND char_length(text) BETWEEN 1 AND 500),
                source_text text NOT NULL,
                status text NOT NULL CHECK (status IN ('draft', 'approved')),
                translated_by uuid NOT NULL REFERENCES access.staff_users (id),
                approved_by uuid REFERENCES access.staff_users (id),
                approved_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                UNIQUE (entity_table, entity_id, field, locale),
                CONSTRAINT reference_translations_field_allowed CHECK ((entity_table, field) IN ({$pairs})),
                CONSTRAINT reference_translations_second_person CHECK (approved_by IS NULL OR approved_by <> translated_by),
                CONSTRAINT reference_translations_approval_complete CHECK (
                  (status = 'approved') = (approved_by IS NOT NULL)
                  AND (approved_by IS NULL) = (approved_at IS NULL))
            )
            SQL,
            "COMMENT ON COLUMN config.reference_translations.source_text IS 'The English this was made from. When the English changes, the translation is no longer shown until it is checked again.'",

            // The current English of an allowed field, or NULL when the row
            // does not exist. Table and column names come from the allow-list
            // only, never from the caller as such.
            <<<'SQL'
            CREATE FUNCTION config.reference_source(p_table text, p_id uuid, p_field text) RETURNS text
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              f record;
              result text;
            BEGIN
              SELECT r.entity_table, r.field INTO f FROM config.reference_fields() r
              WHERE r.entity_table = p_table AND r.field = p_field;
              IF NOT FOUND THEN
                RAISE EXCEPTION '%.% cannot be translated', p_table, p_field USING ERRCODE = '22023';
              END IF;

              EXECUTE format('SELECT %I FROM %I.%I WHERE id = $1', f.field,
                split_part(f.entity_table, '.', 1), split_part(f.entity_table, '.', 2))
                INTO result USING p_id;

              RETURN result;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION config.reference_source(text, uuid, text) FROM PUBLIC',

            <<<'SQL'
            CREATE FUNCTION config.edit_reference_translation(p_table text, p_id uuid, p_field text, p_locale text, p_text text, p_source_ip inet)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              actor_role text;
              english text;
              t config.reference_translations;
            BEGIN
              IF p_locale IS NULL OR p_locale NOT IN ('har', 'om', 'am') THEN
                RAISE EXCEPTION 'translations are for har, om or am; English is on the row' USING ERRCODE = '22023';
              END IF;

              IF actor IS NOT NULL AND config.staff_acts_for_locale('translator', p_locale) THEN
                actor_role := 'translator';
              ELSIF actor IS NOT NULL AND config.staff_acts_for_locale('language_reviewer', p_locale) THEN
                actor_role := 'language_reviewer';
              ELSE
                RAISE EXCEPTION 'only a translator or language reviewer for % edits its strings', p_locale
                  USING ERRCODE = '42501';
              END IF;

              english := config.reference_source(p_table, p_id, p_field);
              IF english IS NULL THEN
                RAISE EXCEPTION 'no such row, or nothing in English to translate' USING ERRCODE = 'P0002';
              END IF;

              SELECT * INTO t FROM config.reference_translations
              WHERE entity_table = p_table AND entity_id = p_id AND field = p_field AND locale = p_locale FOR UPDATE;
              IF FOUND AND t.text = btrim(p_text) AND t.source_text = english THEN
                RETURN t.id;
              END IF;

              INSERT INTO config.reference_translations AS r
                (entity_table, entity_id, field, locale, text, source_text, status, translated_by)
              VALUES (p_table, p_id, p_field, p_locale, btrim(p_text), english, 'draft', actor)
              ON CONFLICT (entity_table, entity_id, field, locale) DO UPDATE
                SET text = excluded.text, source_text = excluded.source_text, status = 'draft',
                    translated_by = excluded.translated_by, approved_by = NULL, approved_at = NULL,
                    updated_at = now()
              RETURNING * INTO t;

              PERFORM audit.append('staff', actor, actor_role, 'translation.reference_edited', NULL,
                'config.reference_translations:' || t.id::text,
                jsonb_build_object('entity', p_table || ':' || p_id::text, 'field', p_field, 'locale', p_locale),
                p_source_ip);

              RETURN t.id;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION config.edit_reference_translation(text, uuid, text, text, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION config.edit_reference_translation(text, uuid, text, text, text, inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION config.approve_reference_translation(p_table text, p_id uuid, p_field text, p_locale text, p_source_ip inet)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              t config.reference_translations;
            BEGIN
              IF actor IS NULL OR p_locale IS NULL OR NOT config.staff_acts_for_locale('language_reviewer', p_locale) THEN
                RAISE EXCEPTION 'only a language reviewer for % approves its strings', coalesce(p_locale, '?')
                  USING ERRCODE = '42501';
              END IF;

              SELECT * INTO t FROM config.reference_translations
              WHERE entity_table = p_table AND entity_id = p_id AND field = p_field AND locale = p_locale FOR UPDATE;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no % translation of this field', p_locale USING ERRCODE = 'P0002';
              END IF;
              IF t.translated_by = actor THEN
                RAISE EXCEPTION 'a reviewer cannot approve their own string' USING ERRCODE = '42501';
              END IF;
              IF t.status = 'approved' THEN
                RETURN t.id;
              END IF;
              IF config.reference_source(p_table, p_id, p_field) IS DISTINCT FROM t.source_text THEN
                RAISE EXCEPTION 'the English changed after this draft; it must be checked again first'
                  USING ERRCODE = '22023';
              END IF;

              UPDATE config.reference_translations
                SET status = 'approved', approved_by = actor, approved_at = now(), updated_at = now()
                WHERE id = t.id;

              PERFORM audit.append('staff', actor, 'language_reviewer', 'translation.reference_approved', NULL,
                'config.reference_translations:' || t.id::text,
                jsonb_build_object('entity', p_table || ':' || p_id::text, 'field', p_field, 'locale', p_locale),
                p_source_ip);

              RETURN t.id;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION config.approve_reference_translation(text, uuid, text, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION config.approve_reference_translation(text, uuid, text, text, inet) TO gms_staff',

            // The text to show for one field: the first locale in the chain
            // with an approved translation of the current English, else the
            // English itself. NULL English (no row) gives NULL.
            <<<'SQL'
            CREATE FUNCTION config.translated(p_table text, p_id uuid, p_field text, p_english text, p_locales text[],
                                              OUT text text, OUT lang text)
            LANGUAGE sql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT coalesce(t.text, p_english), CASE WHEN t.text IS NOT NULL THEN t.locale WHEN p_english IS NOT NULL THEN 'en' END
              FROM (SELECT 1) one
              LEFT JOIN LATERAL (
                SELECT r.text, r.locale
                FROM config.reference_translations r
                WHERE r.entity_table = p_table AND r.entity_id = p_id AND r.field = p_field
                  AND r.status = 'approved' AND r.source_text = p_english
                  AND r.locale = ANY (p_locales)
                ORDER BY array_position(p_locales, r.locale)
                LIMIT 1
              ) t ON true
            $$
            SQL,

            'DROP FUNCTION citizen.geography()',
            <<<'SQL'
            CREATE FUNCTION citizen.geography(p_locales text[] DEFAULT '{}')
            RETURNS TABLE (woreda_id uuid, woreda_code text, woreda_name text, woreda_name_lang text, woreda_kind text,
                           kebele_id uuid, kebele_code text, kebele_name text, kebele_name_lang text)
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT w.id, w.code, wn.text, wn.lang, w.kind, k.id, k.code, kn.text, kn.lang
              FROM directory.woredas w
              LEFT JOIN directory.kebeles k ON k.woreda_id = w.id AND k.active
              CROSS JOIN LATERAL config.translated('directory.woredas', w.id, 'name', w.name, p_locales) wn
              CROSS JOIN LATERAL config.translated('directory.kebeles', k.id, 'name', k.name, p_locales) kn
              WHERE w.active
              ORDER BY w.code, k.code
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.geography(text[]) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.geography(text[]) TO gms_citizen',

            'DROP FUNCTION citizen.referral_destinations()',
            <<<'SQL'
            CREATE FUNCTION citizen.referral_destinations(p_locales text[] DEFAULT '{}')
            RETURNS TABLE (code text, kind text, name text, name_lang text, contact text, hours text, hours_lang text)
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT r.code, r.kind, n.text, n.lang, r.contact, h.text, h.lang
              FROM directory.referral_destinations r
              CROSS JOIN LATERAL config.translated('directory.referral_destinations', r.id, 'name', r.name, p_locales) n
              CROSS JOIN LATERAL config.translated('directory.referral_destinations', r.id, 'hours', r.hours, p_locales) h
              WHERE r.active
              ORDER BY r.kind, r.code
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.referral_destinations(text[]) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.referral_destinations(text[]) TO gms_citizen',

            'ALTER TABLE config.reference_translations ENABLE ROW LEVEL SECURITY',
            'CREATE POLICY everyone_reads ON config.reference_translations FOR SELECT TO gms_staff, gms_worker USING (true)',
            'GRANT SELECT ON config.reference_translations TO gms_staff, gms_worker',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION citizen.referral_destinations(text[])',
            <<<'SQL'
            CREATE FUNCTION citizen.referral_destinations()
            RETURNS TABLE (code text, kind text, name text, contact text, hours text)
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT r.code, r.kind, r.name, r.contact, r.hours
              FROM directory.referral_destinations r
              WHERE r.active
              ORDER BY r.kind, r.code
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.referral_destinations() FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.referral_destinations() TO gms_citizen',
            'DROP FUNCTION citizen.geography(text[])',
            <<<'SQL'
            CREATE FUNCTION citizen.geography()
            RETURNS TABLE (woreda_id uuid, woreda_code text, woreda_name text, woreda_kind text,
                           kebele_id uuid, kebele_code text, kebele_name text)
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT w.id, w.code, w.name, w.kind, k.id, k.code, k.name
              FROM directory.woredas w
              LEFT JOIN directory.kebeles k ON k.woreda_id = w.id AND k.active
              WHERE w.active
              ORDER BY w.code, k.code
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.geography() FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.geography() TO gms_citizen',
            'DROP FUNCTION config.translated(text, uuid, text, text, text[])',
            'DROP FUNCTION config.approve_reference_translation(text, uuid, text, text, inet)',
            'DROP FUNCTION config.edit_reference_translation(text, uuid, text, text, text, inet)',
            'DROP FUNCTION config.reference_source(text, uuid, text)',
            'DROP TABLE config.reference_translations',
            'DROP FUNCTION config.reference_fields()',
        ]);
    }
};
