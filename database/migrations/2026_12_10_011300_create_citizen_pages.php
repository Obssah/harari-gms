<?php

use App\Database\OwnerMigration;

/*
| The citizen site's own pages, versioned and approved (issue #342;
| screen-index.md A27 and A29; i18n.md §3, "Reference data shown to
| citizens"; Q131). Part a, Lane 1.
|
| - config.citizen_pages: one title and body per page, locale and version,
|   draft, approved or retired. The pages are fixed
|   (config.citizen_page_keys): rights, what_counts, whistleblower,
|   privacy, help and accessibility. A page and locale has at most one
|   draft and one approved version; an approved text never changes and is
|   only retired when the next version is approved.
| - The body is plain text: a blank line starts a new paragraph. The sites
|   show it as text, never as HTML.
| - The same people as the notice templates (D08, Q99): a translator or
|   language reviewer for the locale, or a content owner for English, saves
|   the draft; a language reviewer for the locale who did not save it
|   approves it. Both steps are on the audit chain, without the texts.
| - A translation is made from the approved English, and keeps its version.
|   Once a newer English is approved, the citizen site stops showing it and
|   goes down the chain (har → am → en, om → en), as reference data does; a
|   draft made from an older English is saved again before approval.
| - citizen.page(page, locales) and citizen.pages(locales), for
|   gms_citizen: one page, and the list of pages with an approved English.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE FUNCTION config.citizen_page_keys() RETURNS text[]
            LANGUAGE sql IMMUTABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT ARRAY['rights', 'what_counts', 'whistleblower', 'privacy', 'help', 'accessibility']
            $$
            SQL,
            "COMMENT ON FUNCTION config.citizen_page_keys() IS 'A27, A29: the citizen site''s own pages, in the order the site lists them (Q131). Keep in step with CitizenPages::PAGES.'",
            'REVOKE EXECUTE ON FUNCTION config.citizen_page_keys() FROM PUBLIC',

            <<<'SQL'
            CREATE TABLE config.citizen_pages (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                page text NOT NULL CHECK (page = ANY (config.citizen_page_keys())),
                locale text NOT NULL CHECK (locale IN ('en', 'am', 'om', 'har')),
                version integer NOT NULL CHECK (version >= 1),
                title text NOT NULL CHECK (title = btrim(title) AND char_length(title) BETWEEN 1 AND 120 AND title !~ '[\r\n]'),
                body text NOT NULL CHECK (body = btrim(body) AND char_length(body) BETWEEN 1 AND 20000 AND body !~ '\r'),
                english_version integer CHECK (english_version >= 1),
                status text NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'approved', 'retired')),
                saved_by uuid NOT NULL REFERENCES access.staff_users (id),
                saved_at timestamptz NOT NULL DEFAULT now(),
                approved_by uuid REFERENCES access.staff_users (id),
                approved_at timestamptz,
                retired_at timestamptz,
                UNIQUE (page, locale, version),
                CONSTRAINT citizen_pages_made_from_english CHECK ((locale = 'en') = (english_version IS NULL)),
                CONSTRAINT citizen_pages_second_person CHECK (approved_by IS NULL OR approved_by <> saved_by),
                CONSTRAINT citizen_pages_approval_complete CHECK (
                  (status = 'draft') = (approved_by IS NULL) AND (approved_by IS NULL) = (approved_at IS NULL)),
                CONSTRAINT citizen_pages_retired_dated CHECK ((status = 'retired') = (retired_at IS NOT NULL))
            )
            SQL,
            "CREATE UNIQUE INDEX citizen_pages_one_draft ON config.citizen_pages (page, locale) WHERE status = 'draft'",
            "CREATE UNIQUE INDEX citizen_pages_one_approved ON config.citizen_pages (page, locale) WHERE status = 'approved'",
            "COMMENT ON TABLE config.citizen_pages IS 'A27, A29: the citizen site''s own pages per page, locale and version; written only through config.save_citizen_page and config.approve_citizen_page (Q131).'",
            "COMMENT ON COLUMN config.citizen_pages.english_version IS 'For a translation, the approved English version it was made from; NULL for English.'",
            'ALTER TABLE config.citizen_pages ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE config.citizen_pages FORCE ROW LEVEL SECURITY',
            'CREATE POLICY staff_reads ON config.citizen_pages FOR SELECT TO gms_staff USING (true)',
            'GRANT SELECT ON config.citizen_pages TO gms_staff',

            // An approved or retired text never changes; approved only turns retired.
            <<<'SQL'
            CREATE FUNCTION config.keep_citizen_page() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF OLD.status <> 'draft' AND (
                   NEW.title IS DISTINCT FROM OLD.title OR NEW.body IS DISTINCT FROM OLD.body
                OR NEW.english_version IS DISTINCT FROM OLD.english_version
                OR NEW.saved_by IS DISTINCT FROM OLD.saved_by OR NEW.saved_at IS DISTINCT FROM OLD.saved_at
                OR NEW.approved_by IS DISTINCT FROM OLD.approved_by OR NEW.approved_at IS DISTINCT FROM OLD.approved_at
                OR (OLD.status = 'retired' AND NEW.status <> 'retired')
                OR (OLD.status = 'approved' AND NEW.status NOT IN ('approved', 'retired'))) THEN
                RAISE EXCEPTION 'an approved page never changes; save a new version' USING ERRCODE = '23514';
              END IF;
              IF NEW.page IS DISTINCT FROM OLD.page OR NEW.locale IS DISTINCT FROM OLD.locale OR NEW.version IS DISTINCT FROM OLD.version THEN
                RAISE EXCEPTION 'a page version keeps its page, locale and version' USING ERRCODE = '23514';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION config.keep_citizen_page() FROM PUBLIC',
            <<<'SQL'
            CREATE TRIGGER keep_citizen_page BEFORE UPDATE ON config.citizen_pages
            FOR EACH ROW EXECUTE FUNCTION config.keep_citizen_page()
            SQL,

            <<<'SQL'
            CREATE FUNCTION config.save_citizen_page(p_page text, p_locale text, p_title text, p_body text, p_source_ip inet)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              actor_role text;
              english integer;
              t config.citizen_pages;
            BEGIN
              IF p_page IS NULL OR NOT p_page = ANY (config.citizen_page_keys()) THEN
                RAISE EXCEPTION 'no such page' USING ERRCODE = '22023';
              END IF;
              IF p_locale IS NULL OR p_locale NOT IN ('en', 'am', 'om', 'har') THEN
                RAISE EXCEPTION 'pages are in en, am, om or har' USING ERRCODE = '22023';
              END IF;
              IF actor IS NOT NULL AND config.staff_acts_for_locale('translator', p_locale) THEN
                actor_role := 'translator';
              ELSIF actor IS NOT NULL AND config.staff_acts_for_locale('language_reviewer', p_locale) THEN
                actor_role := 'language_reviewer';
              ELSIF actor IS NOT NULL AND p_locale = 'en' AND directory.staff_acts_as('content_owner') THEN
                actor_role := 'content_owner';
              ELSE
                RAISE EXCEPTION 'only a translator or language reviewer for %, or a content owner for English, saves its pages', p_locale
                  USING ERRCODE = '42501';
              END IF;
              IF p_locale <> 'en' THEN
                SELECT version INTO english FROM config.citizen_pages
                WHERE page = p_page AND locale = 'en' AND status = 'approved';
                IF english IS NULL THEN
                  RAISE EXCEPTION 'a translation is made from the approved English, and there is none yet' USING ERRCODE = '55000';
                END IF;
              END IF;

              SELECT * INTO t FROM config.citizen_pages
              WHERE page = p_page AND locale = p_locale AND status = 'draft' FOR UPDATE;
              IF FOUND THEN
                UPDATE config.citizen_pages
                SET title = btrim(p_title), body = btrim(p_body), english_version = english, saved_by = actor, saved_at = now()
                WHERE id = t.id RETURNING * INTO t;
              ELSE
                PERFORM pg_advisory_xact_lock(hashtext('config.citizen_pages:' || p_page || ':' || p_locale));
                INSERT INTO config.citizen_pages (page, locale, version, title, body, english_version, saved_by)
                SELECT p_page, p_locale, coalesce(max(c.version), 0) + 1, btrim(p_title), btrim(p_body), english, actor
                FROM config.citizen_pages c WHERE c.page = p_page AND c.locale = p_locale
                RETURNING * INTO t;
              END IF;

              PERFORM audit.append('staff', actor, actor_role, 'config.citizen_page_saved', NULL,
                'config.citizen_pages:' || t.id::text,
                jsonb_build_object('page', p_page, 'locale', p_locale, 'version', t.version), p_source_ip);
              RETURN t.id;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION config.save_citizen_page(text, text, text, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION config.save_citizen_page(text, text, text, text, inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION config.approve_citizen_page(p_page text, p_locale text, p_source_ip inet)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              t config.citizen_pages;
            BEGIN
              IF actor IS NULL OR p_locale IS NULL OR NOT config.staff_acts_for_locale('language_reviewer', p_locale) THEN
                RAISE EXCEPTION 'only a language reviewer for % approves its pages', coalesce(p_locale, '?') USING ERRCODE = '42501';
              END IF;
              SELECT * INTO t FROM config.citizen_pages
              WHERE page = p_page AND locale = p_locale AND status = 'draft' FOR UPDATE;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no draft of this page in %', p_locale USING ERRCODE = 'P0002';
              END IF;
              IF t.saved_by = actor THEN
                RAISE EXCEPTION 'a reviewer cannot approve a draft they saved' USING ERRCODE = '42501';
              END IF;
              IF p_locale <> 'en' AND t.english_version IS DISTINCT FROM (
                   SELECT version FROM config.citizen_pages WHERE page = p_page AND locale = 'en' AND status = 'approved') THEN
                RAISE EXCEPTION 'the English changed since this draft was saved; save it again from the new English' USING ERRCODE = '55000';
              END IF;

              UPDATE config.citizen_pages SET status = 'retired', retired_at = now()
              WHERE page = p_page AND locale = p_locale AND status = 'approved';
              UPDATE config.citizen_pages SET status = 'approved', approved_by = actor, approved_at = now()
              WHERE id = t.id;

              PERFORM audit.append('staff', actor, 'language_reviewer', 'config.citizen_page_approved', NULL,
                'config.citizen_pages:' || t.id::text,
                jsonb_build_object('page', p_page, 'locale', p_locale, 'version', t.version), p_source_ip);
              RETURN t.id;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION config.approve_citizen_page(text, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION config.approve_citizen_page(text, text, inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION citizen.page(p_page text, p_locales text[] DEFAULT '{}')
            RETURNS TABLE (page text, title text, body text, lang text, approved_on date)
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT c.page, c.title, c.body, c.locale, sla.local_day(c.approved_at)
              FROM config.citizen_pages c
              JOIN config.citizen_pages en
                ON en.page = c.page AND en.locale = 'en' AND en.status = 'approved'
              WHERE c.page = p_page AND c.status = 'approved'
                AND (c.locale = 'en' OR (c.locale = ANY (p_locales) AND c.english_version = en.version))
              ORDER BY coalesce(array_position(p_locales, c.locale), cardinality(p_locales) + 1)
              LIMIT 1
            $$
            SQL,
            "COMMENT ON FUNCTION citizen.page(text, text[]) IS 'A27, A29: one page in the first locale with an approved translation of the current English, else in English; no row before an English is approved (Q131).'",
            'REVOKE EXECUTE ON FUNCTION citizen.page(text, text[]) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.page(text, text[]) TO gms_citizen',

            <<<'SQL'
            CREATE FUNCTION citizen.pages(p_locales text[] DEFAULT '{}')
            RETURNS TABLE (page text, title text, lang text, approved_on date)
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT p.page, p.title, p.lang, p.approved_on
              FROM unnest(config.citizen_page_keys()) WITH ORDINALITY AS k (page, n)
              CROSS JOIN LATERAL citizen.page(k.page, p_locales) p
              ORDER BY k.n
            $$
            SQL,
            "COMMENT ON FUNCTION citizen.pages(text[]) IS 'A27, A29: the pages with an approved English, in the site''s order, each title as citizen.page gives it (Q131).'",
            'REVOKE EXECUTE ON FUNCTION citizen.pages(text[]) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.pages(text[]) TO gms_citizen',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION citizen.pages(text[])',
            'DROP FUNCTION citizen.page(text, text[])',
            'DROP FUNCTION config.approve_citizen_page(text, text, inet)',
            'DROP FUNCTION config.save_citizen_page(text, text, text, text, inet)',
            'DROP TABLE config.citizen_pages',
            'DROP FUNCTION config.keep_citizen_page()',
            'DROP FUNCTION config.citizen_page_keys()',
        ]);
    }
};
