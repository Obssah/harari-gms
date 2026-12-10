<?php

use App\Database\OwnerMigration;

/*
| The translation glossary (issue #98; i18n.md §4.1 rule 4; port list
| part 3). Module M11, Lane 2.
|
| - config.glossary_entries: an agreed English term ("grievance",
|   "receipt", an office name) with notes on its use. Any translator or
|   language reviewer adds one. The English is fixed once written, so a
|   term never changes meaning under its translations; notes and the
|   active flag can change. Nothing is deleted.
| - config.glossary_terms: one term per entry and locale (har, om, am),
|   by the same rules as UI strings (#92): a translator or language
|   reviewer for the locale drafts it, every change is a draft, and a
|   different language reviewer for the locale approves it.
| - Only approved terms of active entries count: config.approved_glossary
|   lists them for the kit export's notes and the import's warning.
| - Every change goes through a function here and writes an audit event
|   with the old and new text. Staff and the worker read; nobody writes
|   directly.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE config.glossary_entries (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                english text NOT NULL CHECK (english = btrim(english) AND char_length(english) BETWEEN 2 AND 120),
                notes text NOT NULL DEFAULT '' CHECK (char_length(notes) <= 2000),
                active boolean NOT NULL DEFAULT true,
                created_by uuid NOT NULL REFERENCES access.staff_users (id),
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now()
            )
            SQL,
            'CREATE UNIQUE INDEX glossary_entries_english_key ON config.glossary_entries (lower(english))',

            <<<'SQL'
            CREATE TABLE config.glossary_terms (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                entry_id uuid NOT NULL REFERENCES config.glossary_entries (id),
                locale text NOT NULL CHECK (locale IN ('har', 'om', 'am')),
                term text NOT NULL CHECK (term = btrim(term) AND char_length(term) BETWEEN 1 AND 120),
                status text NOT NULL CHECK (status IN ('draft', 'approved')),
                translated_by uuid NOT NULL REFERENCES access.staff_users (id),
                approved_by uuid REFERENCES access.staff_users (id),
                approved_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                UNIQUE (entry_id, locale),
                CONSTRAINT glossary_terms_second_person CHECK (approved_by IS NULL OR approved_by <> translated_by),
                CONSTRAINT glossary_terms_approval_complete CHECK (
                  (status = 'approved') = (approved_by IS NOT NULL)
                  AND (approved_by IS NULL) = (approved_at IS NULL))
            )
            SQL,

            // A translator or language reviewer, for any locale.
            <<<'SQL'
            CREATE FUNCTION config.staff_translates() RETURNS text
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT a.role
              FROM access.role_assignments a
              JOIN access.staff_users s ON s.id = a.staff_user_id
              WHERE a.staff_user_id = access.current_staff_id()
                AND s.status = 'active'
                AND a.role IN ('translator', 'language_reviewer')
                AND a.scope_kind = 'locale'
                AND now() <@ tstzrange(a.valid_from, a.valid_to)
              ORDER BY a.role DESC
              LIMIT 1
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION config.staff_translates() FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION config.staff_translates() TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION config.add_glossary_entry(p_english text, p_notes text, p_source_ip inet) RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              actor_role text := config.staff_translates();
              e config.glossary_entries;
            BEGIN
              IF actor IS NULL OR actor_role IS NULL THEN
                RAISE EXCEPTION 'only a translator or language reviewer adds glossary entries' USING ERRCODE = '42501';
              END IF;

              INSERT INTO config.glossary_entries (english, notes, created_by)
              VALUES (btrim(p_english), coalesce(btrim(p_notes), ''), actor)
              RETURNING * INTO e;

              PERFORM audit.append('staff', actor, actor_role, 'glossary.entry_added', NULL,
                'config.glossary_entries:' || e.id::text,
                jsonb_build_object('english', e.english, 'notes', e.notes), p_source_ip);

              RETURN e.id;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION config.add_glossary_entry(text, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION config.add_glossary_entry(text, text, inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION config.update_glossary_entry(p_entry uuid, p_notes text, p_active boolean, p_source_ip inet) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              actor_role text := config.staff_translates();
              e config.glossary_entries;
              changes jsonb := '{}';
            BEGIN
              IF actor IS NULL OR actor_role IS NULL THEN
                RAISE EXCEPTION 'only a translator or language reviewer changes glossary entries' USING ERRCODE = '42501';
              END IF;

              SELECT * INTO e FROM config.glossary_entries WHERE id = p_entry FOR UPDATE;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no such glossary entry' USING ERRCODE = 'P0002';
              END IF;

              IF p_notes IS NOT NULL AND btrim(p_notes) <> e.notes THEN
                changes := changes || jsonb_build_object('notes', jsonb_build_array(e.notes, btrim(p_notes)));
              END IF;
              IF p_active IS NOT NULL AND p_active <> e.active THEN
                changes := changes || jsonb_build_object('active', jsonb_build_array(e.active, p_active));
              END IF;
              IF changes = '{}' THEN
                RETURN;
              END IF;

              UPDATE config.glossary_entries
                SET notes = coalesce(btrim(p_notes), notes), active = coalesce(p_active, active), updated_at = now()
                WHERE id = p_entry;

              PERFORM audit.append('staff', actor, actor_role, 'glossary.entry_updated', NULL,
                'config.glossary_entries:' || p_entry::text, jsonb_build_object('changes', changes), p_source_ip);
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION config.update_glossary_entry(uuid, text, boolean, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION config.update_glossary_entry(uuid, text, boolean, inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION config.edit_glossary_term(p_entry uuid, p_locale text, p_term text, p_source_ip inet) RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              actor_role text;
              t config.glossary_terms;
              old_term text;
            BEGIN
              IF p_locale IS NULL OR p_locale NOT IN ('har', 'om', 'am') THEN
                RAISE EXCEPTION 'glossary terms are for har, om or am; English is the entry' USING ERRCODE = '22023';
              END IF;

              IF actor IS NOT NULL AND config.staff_acts_for_locale('translator', p_locale) THEN
                actor_role := 'translator';
              ELSIF actor IS NOT NULL AND config.staff_acts_for_locale('language_reviewer', p_locale) THEN
                actor_role := 'language_reviewer';
              ELSE
                RAISE EXCEPTION 'only a translator or language reviewer for % edits its terms', p_locale
                  USING ERRCODE = '42501';
              END IF;

              IF NOT EXISTS (SELECT 1 FROM config.glossary_entries WHERE id = p_entry AND active) THEN
                RAISE EXCEPTION 'no such active glossary entry' USING ERRCODE = 'P0002';
              END IF;

              SELECT * INTO t FROM config.glossary_terms WHERE entry_id = p_entry AND locale = p_locale FOR UPDATE;
              IF FOUND AND t.term = btrim(p_term) THEN
                RETURN t.id;
              END IF;
              old_term := t.term;

              INSERT INTO config.glossary_terms AS g (entry_id, locale, term, status, translated_by)
              VALUES (p_entry, p_locale, btrim(p_term), 'draft', actor)
              ON CONFLICT (entry_id, locale) DO UPDATE
                SET term = excluded.term, status = 'draft', translated_by = excluded.translated_by,
                    approved_by = NULL, approved_at = NULL, updated_at = now()
              RETURNING * INTO t;

              PERFORM audit.append('staff', actor, actor_role, 'glossary.term_edited', NULL,
                'config.glossary_terms:' || t.id::text,
                jsonb_build_object('entry', p_entry, 'locale', p_locale, 'from', old_term, 'to', t.term), p_source_ip);

              RETURN t.id;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION config.edit_glossary_term(uuid, text, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION config.edit_glossary_term(uuid, text, text, inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION config.approve_glossary_term(p_entry uuid, p_locale text, p_source_ip inet) RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              t config.glossary_terms;
            BEGIN
              IF actor IS NULL OR p_locale IS NULL OR NOT config.staff_acts_for_locale('language_reviewer', p_locale) THEN
                RAISE EXCEPTION 'only a language reviewer for % approves its terms', coalesce(p_locale, '?')
                  USING ERRCODE = '42501';
              END IF;

              SELECT * INTO t FROM config.glossary_terms WHERE entry_id = p_entry AND locale = p_locale FOR UPDATE;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no % term for this entry', p_locale USING ERRCODE = 'P0002';
              END IF;
              IF t.translated_by = actor THEN
                RAISE EXCEPTION 'a reviewer cannot approve their own term' USING ERRCODE = '42501';
              END IF;
              IF t.status = 'approved' THEN
                RETURN t.id;
              END IF;

              UPDATE config.glossary_terms
                SET status = 'approved', approved_by = actor, approved_at = now(), updated_at = now()
                WHERE id = t.id;

              PERFORM audit.append('staff', actor, 'language_reviewer', 'glossary.term_approved', NULL,
                'config.glossary_terms:' || t.id::text,
                jsonb_build_object('entry', p_entry, 'locale', p_locale, 'term', t.term), p_source_ip);

              RETURN t.id;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION config.approve_glossary_term(uuid, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION config.approve_glossary_term(uuid, text, inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION config.approved_glossary(p_locale text)
            RETURNS TABLE (english text, term text, notes text)
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT e.english, t.term, e.notes
              FROM config.glossary_terms t
              JOIN config.glossary_entries e ON e.id = t.entry_id
              WHERE t.locale = p_locale AND t.status = 'approved' AND e.active
              ORDER BY lower(e.english)
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION config.approved_glossary(text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION config.approved_glossary(text) TO gms_staff, gms_worker',

            'ALTER TABLE config.glossary_entries ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE config.glossary_terms ENABLE ROW LEVEL SECURITY',
            'CREATE POLICY everyone_reads ON config.glossary_entries FOR SELECT TO gms_staff, gms_worker USING (true)',
            'CREATE POLICY everyone_reads ON config.glossary_terms FOR SELECT TO gms_staff, gms_worker USING (true)',
            'GRANT SELECT ON config.glossary_entries, config.glossary_terms TO gms_staff, gms_worker',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION config.approved_glossary(text)',
            'DROP FUNCTION config.approve_glossary_term(uuid, text, inet)',
            'DROP FUNCTION config.edit_glossary_term(uuid, text, text, inet)',
            'DROP FUNCTION config.update_glossary_entry(uuid, text, boolean, inet)',
            'DROP FUNCTION config.add_glossary_entry(text, text, inet)',
            'DROP FUNCTION config.staff_translates()',
            'DROP TABLE config.glossary_terms',
            'DROP TABLE config.glossary_entries',
        ]);
    }
};
