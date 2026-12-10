<?php

use App\Database\OwnerMigration;

/*
| UI translations by human translators (issue #92; i18n.md §4;
| data-model.md §3.6; port list part 3). Module M11, Lane 2.
|
| - config.ui_source_strings holds the English text of every key in
|   lang/en.json. The worker syncs it at each release
|   (gms:translations:sync). A key that leaves the file is retired, never
|   deleted, so its translations and their history stay.
| - config.ui_translations holds one string per key and locale (har, om,
|   am). English is the source and is not translated here.
| - Strings change only through config.edit_ui_translation and
|   config.approve_ui_translation:
|   - a translator or language reviewer for that locale edits, and every
|     edit is a draft (i18n §4.1 rule 2)
|   - a language reviewer for that locale approves, never their own string
|     (rule 3; domain-model.md §7)
|   - a string keeps exactly the placeholders and the number of plural
|     forms of its English source (§3.3, §3.4)
|   - each string records the English text it was made from; a draft made
|     from older English cannot be approved until it is checked again
|   - each edit and approval writes a revision and an audit event
| - Approved strings reach the release through gms:translations:export,
|   which writes lang/{locale}.json for a pull request (§4.3). Nothing
|   reads these tables at request time.
|
| Human translators only: there is no column or code path for any other
| source of text (i18n §4.1 rule 1; tests/Architecture/HumanTranslatorsOnlyTest.php).
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE config.ui_source_strings (
                key text PRIMARY KEY CHECK (key ~ '^[a-z][a-z0-9_]*(\.[a-z0-9_]+)+$' AND char_length(key) <= 160),
                text text NOT NULL CHECK (char_length(text) BETWEEN 1 AND 4000),
                retired_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now()
            )
            SQL,
            "COMMENT ON TABLE config.ui_source_strings IS 'The English text of each key in lang/en.json, synced by gms:translations:sync. Retired, never deleted.'",

            <<<'SQL'
            CREATE TABLE config.ui_translations (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                key text NOT NULL REFERENCES config.ui_source_strings (key),
                locale text NOT NULL CHECK (locale IN ('har', 'om', 'am')),
                text text NOT NULL CHECK (char_length(btrim(text)) BETWEEN 1 AND 4000),
                source_text text NOT NULL,
                status text NOT NULL CHECK (status IN ('draft', 'approved')),
                translated_by uuid NOT NULL REFERENCES access.staff_users (id),
                approved_by uuid REFERENCES access.staff_users (id),
                approved_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                UNIQUE (key, locale),
                CONSTRAINT ui_translations_second_person CHECK (approved_by IS NULL OR approved_by <> translated_by),
                CONSTRAINT ui_translations_approval_complete CHECK (
                  (status = 'approved') = (approved_by IS NOT NULL)
                  AND (approved_by IS NULL) = (approved_at IS NULL))
            )
            SQL,
            "COMMENT ON COLUMN config.ui_translations.source_text IS 'The English text this string was made from. When the source changes, the string is stale until checked again.'",

            <<<'SQL'
            CREATE TABLE config.ui_translation_revisions (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                translation_id uuid NOT NULL REFERENCES config.ui_translations (id),
                action text NOT NULL CHECK (action IN ('edited', 'approved')),
                text text NOT NULL,
                source_text text NOT NULL,
                actor uuid NOT NULL REFERENCES access.staff_users (id),
                created_at timestamptz NOT NULL DEFAULT now()
            )
            SQL,
            "COMMENT ON TABLE config.ui_translation_revisions IS 'Append-only: written by config.edit_ui_translation and config.approve_ui_translation only.'",
            'CREATE INDEX ui_translation_revisions_translation_id_idx ON config.ui_translation_revisions (translation_id)',

            // Laravel's :name placeholders, sorted and distinct.
            <<<'SQL'
            CREATE FUNCTION config.placeholders(p_text text) RETURNS text[]
            LANGUAGE sql IMMUTABLE STRICT
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT coalesce(array_agg(DISTINCT m[1] ORDER BY m[1]), '{}')
              FROM regexp_matches(p_text, ':([A-Za-z_][A-Za-z0-9_]*)', 'g') AS m
            $$
            SQL,

            <<<'SQL'
            CREATE FUNCTION config.plural_forms(p_text text) RETURNS integer
            LANGUAGE sql IMMUTABLE STRICT
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT array_length(string_to_array(p_text, '|'), 1)
            $$
            SQL,

            // Does the current staff member hold $role for $locale now?
            <<<'SQL'
            CREATE FUNCTION config.staff_acts_for_locale(p_role text, p_locale text) RETURNS boolean
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT EXISTS (
                SELECT 1
                FROM access.role_assignments a
                JOIN access.staff_users s ON s.id = a.staff_user_id
                WHERE a.staff_user_id = access.current_staff_id()
                  AND s.status = 'active'
                  AND a.role = p_role
                  AND a.scope_kind = 'locale'
                  AND a.scope_locale = p_locale
                  AND now() <@ tstzrange(a.valid_from, a.valid_to))
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION config.staff_acts_for_locale(text, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION config.staff_acts_for_locale(text, text) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION config.edit_ui_translation(p_key text, p_locale text, p_text text, p_source_ip inet)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              actor_role text;
              src config.ui_source_strings;
              t config.ui_translations;
            BEGIN
              IF p_locale IS NULL OR p_locale NOT IN ('har', 'om', 'am') THEN
                RAISE EXCEPTION 'translations are for har, om or am; English is the source'
                  USING ERRCODE = '22023';
              END IF;

              IF actor IS NOT NULL AND config.staff_acts_for_locale('translator', p_locale) THEN
                actor_role := 'translator';
              ELSIF actor IS NOT NULL AND config.staff_acts_for_locale('language_reviewer', p_locale) THEN
                actor_role := 'language_reviewer';
              ELSE
                RAISE EXCEPTION 'only a translator or language reviewer for % edits its strings', p_locale
                  USING ERRCODE = '42501';
              END IF;

              SELECT * INTO src FROM config.ui_source_strings WHERE key = p_key;
              IF NOT FOUND OR src.retired_at IS NOT NULL THEN
                RAISE EXCEPTION 'no such key in lang/en.json' USING ERRCODE = 'P0002';
              END IF;

              IF p_text IS NULL OR char_length(btrim(p_text)) = 0 THEN
                RAISE EXCEPTION 'a translation cannot be empty; leave the key untranslated instead'
                  USING ERRCODE = '22023';
              END IF;

              IF config.placeholders(p_text) <> config.placeholders(src.text) THEN
                RAISE EXCEPTION 'key %: the placeholders must be exactly %', p_key, config.placeholders(src.text)
                  USING ERRCODE = '22023';
              END IF;

              IF config.plural_forms(p_text) <> config.plural_forms(src.text) THEN
                RAISE EXCEPTION 'key %: the English text has % plural forms', p_key, config.plural_forms(src.text)
                  USING ERRCODE = '22023';
              END IF;

              SELECT * INTO t FROM config.ui_translations WHERE key = p_key AND locale = p_locale FOR UPDATE;

              -- Saving the same text against the same English changes nothing,
              -- whoever saves it: an approval is not lost to a no-op.
              IF FOUND AND t.text = p_text AND t.source_text = src.text THEN
                RETURN t.id;
              END IF;

              INSERT INTO config.ui_translations AS u (key, locale, text, source_text, status, translated_by)
              VALUES (p_key, p_locale, p_text, src.text, 'draft', actor)
              ON CONFLICT (key, locale) DO UPDATE
                SET text = excluded.text,
                    source_text = excluded.source_text,
                    status = 'draft',
                    translated_by = excluded.translated_by,
                    approved_by = NULL,
                    approved_at = NULL,
                    updated_at = now()
              RETURNING * INTO t;

              INSERT INTO config.ui_translation_revisions (translation_id, action, text, source_text, actor)
              VALUES (t.id, 'edited', t.text, t.source_text, actor);

              PERFORM audit.append('staff', actor, actor_role, 'translation.edited', NULL,
                'config.ui_translations:' || t.id::text,
                jsonb_build_object('key', p_key, 'locale', p_locale), p_source_ip);

              RETURN t.id;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION config.edit_ui_translation(text, text, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION config.edit_ui_translation(text, text, text, inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION config.approve_ui_translation(p_key text, p_locale text, p_source_ip inet)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              src config.ui_source_strings;
              t config.ui_translations;
            BEGIN
              IF actor IS NULL OR p_locale IS NULL OR NOT config.staff_acts_for_locale('language_reviewer', p_locale) THEN
                RAISE EXCEPTION 'only a language reviewer for % approves its strings', coalesce(p_locale, '?')
                  USING ERRCODE = '42501';
              END IF;

              SELECT * INTO t FROM config.ui_translations WHERE key = p_key AND locale = p_locale FOR UPDATE;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no % string for key %', p_locale, p_key USING ERRCODE = 'P0002';
              END IF;

              IF t.translated_by = actor THEN
                RAISE EXCEPTION 'a reviewer cannot approve their own string' USING ERRCODE = '42501';
              END IF;

              IF t.status = 'approved' THEN
                RETURN t.id;
              END IF;

              SELECT * INTO src FROM config.ui_source_strings WHERE key = p_key;
              IF src.retired_at IS NOT NULL THEN
                RAISE EXCEPTION 'key % is no longer in lang/en.json', p_key USING ERRCODE = '22023';
              END IF;
              IF src.text <> t.source_text THEN
                RAISE EXCEPTION 'the English text of % changed after this draft; it must be checked again first', p_key
                  USING ERRCODE = '22023';
              END IF;

              UPDATE config.ui_translations
                SET status = 'approved', approved_by = actor, approved_at = now(), updated_at = now()
                WHERE id = t.id;

              INSERT INTO config.ui_translation_revisions (translation_id, action, text, source_text, actor)
              VALUES (t.id, 'approved', t.text, t.source_text, actor);

              PERFORM audit.append('staff', actor, 'language_reviewer', 'translation.approved', NULL,
                'config.ui_translations:' || t.id::text,
                jsonb_build_object('key', p_key, 'locale', p_locale), p_source_ip);

              RETURN t.id;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION config.approve_ui_translation(text, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION config.approve_ui_translation(text, text, inet) TO gms_staff',

            // The worker syncs the English source from lang/en.json.
            <<<'SQL'
            CREATE FUNCTION config.sync_ui_source_strings(p_strings jsonb)
            RETURNS TABLE (added integer, changed integer, retired integer, restored integer)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              n_added integer;
              n_changed integer;
              n_retired integer;
              n_restored integer;
              changed_keys text[];
            BEGIN
              IF p_strings IS NULL OR jsonb_typeof(p_strings) <> 'object'
                 OR EXISTS (SELECT 1 FROM jsonb_each(p_strings) e WHERE jsonb_typeof(e.value) <> 'string') THEN
                RAISE EXCEPTION 'expected an object of key → English text' USING ERRCODE = '22023';
              END IF;

              SELECT count(*)::int INTO n_added FROM jsonb_each_text(p_strings) i
              WHERE NOT EXISTS (SELECT 1 FROM config.ui_source_strings s WHERE s.key = i.key);

              SELECT count(*)::int INTO n_restored FROM jsonb_each_text(p_strings) i
              JOIN config.ui_source_strings s ON s.key = i.key WHERE s.retired_at IS NOT NULL;

              SELECT coalesce(array_agg(i.key ORDER BY i.key), '{}') INTO changed_keys FROM jsonb_each_text(p_strings) i
              JOIN config.ui_source_strings s ON s.key = i.key WHERE s.text <> i.value;
              n_changed := cardinality(changed_keys);

              INSERT INTO config.ui_source_strings (key, text)
              SELECT i.key, i.value FROM jsonb_each_text(p_strings) i
              ON CONFLICT (key) DO UPDATE
                SET text = excluded.text, retired_at = NULL, updated_at = now()
                WHERE config.ui_source_strings.text <> excluded.text
                   OR config.ui_source_strings.retired_at IS NOT NULL;

              UPDATE config.ui_source_strings s SET retired_at = now(), updated_at = now()
              WHERE s.retired_at IS NULL AND NOT EXISTS (SELECT 1 FROM jsonb_object_keys(p_strings) k WHERE k = s.key);
              GET DIAGNOSTICS n_retired = ROW_COUNT;

              IF n_added + n_changed + n_retired + n_restored > 0 THEN
                PERFORM audit.append('system', NULL, NULL, 'translation.source_synced', NULL,
                  'config.ui_source_strings:lang-en',
                  jsonb_build_object('added', n_added, 'changed', n_changed, 'retired', n_retired,
                    'restored', n_restored, 'changed_keys', to_jsonb(changed_keys)),
                  NULL);
              END IF;

              RETURN QUERY SELECT n_added, n_changed, n_retired, n_restored;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION config.sync_ui_source_strings(jsonb) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION config.sync_ui_source_strings(jsonb) TO gms_worker',

            // Approved strings of live keys, for the export. A stale string
            // (its English changed since) is still exported, and flagged.
            <<<'SQL'
            CREATE FUNCTION config.approved_ui_translations(p_locale text)
            RETURNS TABLE (key text, text text, stale boolean)
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT t.key, t.text, t.source_text <> s.text
              FROM config.ui_translations t
              JOIN config.ui_source_strings s ON s.key = t.key
              WHERE t.locale = p_locale AND t.status = 'approved' AND s.retired_at IS NULL
              ORDER BY t.key
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION config.approved_ui_translations(text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION config.approved_ui_translations(text) TO gms_staff, gms_worker',

            // Staff and the worker read; nobody writes except the functions.
            'ALTER TABLE config.ui_source_strings ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE config.ui_translations ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE config.ui_translation_revisions ENABLE ROW LEVEL SECURITY',
            'CREATE POLICY everyone_reads ON config.ui_source_strings FOR SELECT TO gms_staff, gms_worker USING (true)',
            'CREATE POLICY everyone_reads ON config.ui_translations FOR SELECT TO gms_staff, gms_worker USING (true)',
            'CREATE POLICY everyone_reads ON config.ui_translation_revisions FOR SELECT TO gms_staff, gms_worker USING (true)',
            'GRANT SELECT ON config.ui_source_strings, config.ui_translations, config.ui_translation_revisions TO gms_staff, gms_worker',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION config.approved_ui_translations(text)',
            'DROP FUNCTION config.sync_ui_source_strings(jsonb)',
            'DROP FUNCTION config.approve_ui_translation(text, text, inet)',
            'DROP FUNCTION config.edit_ui_translation(text, text, text, inet)',
            'DROP FUNCTION config.staff_acts_for_locale(text, text)',
            'DROP FUNCTION config.plural_forms(text)',
            'DROP FUNCTION config.placeholders(text)',
            'DROP TABLE config.ui_translation_revisions',
            'DROP TABLE config.ui_translations',
            'DROP TABLE config.ui_source_strings',
        ]);
    }
};
