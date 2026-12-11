<?php

use App\Database\OwnerMigration;

/*
| Templates, part a: the outside notice texts, versioned (issue #264;
| staff-console-map.md D08; notifications.md §5.1, §5.2; i18n.md §4; Q99).
| Module M5, Lane 1.
|
| - config.message_templates: one text per template, locale and version,
|   draft, approved or retired. A template and locale has at most one draft
|   and one approved version. An approved text never changes; it is only
|   retired when the next version is approved.
| - config.message_template_variables(template): the variables a template
|   may use (notifications.md §5.1; the host name from issue #148). Every
|   ":name" in a text is one of them; the full linter of §5.2 runs in the
|   app before each save and approval (ManageMessageTemplates).
| - config.save_message_template: a translator or language reviewer for
|   the locale, or a content owner in force for English, saves the draft.
|   config.approve_message_template: a language reviewer for the locale who
|   did not save the draft approves it. Both on the audit chain.
| - config.approved_message_template(template, locale): the approved text,
|   for staff and the worker. The sender keeps using the language files
|   until part b.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE FUNCTION config.message_template_variables(p_template text) RETURNS text[]
            LANGUAGE sql IMMUTABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT CASE p_template
                WHEN 'citizen.notice.generic' THEN ARRAY['site', 'tag']
                WHEN 'citizen.notice.discreet' THEN ARRAY['tag']
                WHEN 'staff.alert' THEN ARRAY['count']
              END
            $$
            SQL,
            "COMMENT ON FUNCTION config.message_template_variables(text) IS 'D08: the variables an outside template may use, or NULL for an unknown template (notifications.md §5.1; Q99). Keep in step with TemplateLinter::VARIABLES.'",
            'REVOKE EXECUTE ON FUNCTION config.message_template_variables(text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION config.message_template_variables(text) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION config.message_template_text_fits(p_template text, p_text text) RETURNS boolean
            LANGUAGE sql IMMUTABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT config.message_template_variables(p_template) IS NOT NULL
                AND NOT EXISTS (
                  SELECT 1 FROM regexp_matches(p_text, ':([A-Za-z_]+)', 'g') m
                  WHERE NOT m[1] = ANY (config.message_template_variables(p_template)))
            $$
            SQL,
            "COMMENT ON FUNCTION config.message_template_text_fits(text, text) IS 'D08: true when the template is known and the text uses only its variables (Q99).'",
            'REVOKE EXECUTE ON FUNCTION config.message_template_text_fits(text, text) FROM PUBLIC',

            <<<'SQL'
            CREATE TABLE config.message_templates (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                template text NOT NULL,
                locale text NOT NULL CHECK (locale IN ('en', 'am', 'om', 'har')),
                version integer NOT NULL CHECK (version >= 1),
                text text NOT NULL CHECK (text = btrim(text) AND char_length(text) BETWEEN 1 AND 500),
                status text NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'approved', 'retired')),
                saved_by uuid NOT NULL REFERENCES access.staff_users (id),
                saved_at timestamptz NOT NULL DEFAULT now(),
                approved_by uuid REFERENCES access.staff_users (id),
                approved_at timestamptz,
                retired_at timestamptz,
                UNIQUE (template, locale, version),
                CONSTRAINT message_templates_variables CHECK (config.message_template_text_fits(template, text)),
                CONSTRAINT message_templates_second_person CHECK (approved_by IS NULL OR approved_by <> saved_by),
                CONSTRAINT message_templates_approval_complete CHECK (
                  (status = 'draft') = (approved_by IS NULL) AND (approved_by IS NULL) = (approved_at IS NULL)),
                CONSTRAINT message_templates_retired_dated CHECK ((status = 'retired') = (retired_at IS NOT NULL))
            )
            SQL,
            "CREATE UNIQUE INDEX message_templates_one_draft ON config.message_templates (template, locale) WHERE status = 'draft'",
            "CREATE UNIQUE INDEX message_templates_one_approved ON config.message_templates (template, locale) WHERE status = 'approved'",
            "COMMENT ON TABLE config.message_templates IS 'D08: the outside notice texts per template, locale and version; written only through config.save_message_template and config.approve_message_template (Q99).'",
            'ALTER TABLE config.message_templates ENABLE ROW LEVEL SECURITY',
            'CREATE POLICY everyone_reads ON config.message_templates FOR SELECT TO gms_staff, gms_worker USING (true)',
            'GRANT SELECT ON config.message_templates TO gms_staff, gms_worker',

            // An approved or retired text never changes; approved only turns retired.
            <<<'SQL'
            CREATE FUNCTION config.keep_message_template() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF OLD.status <> 'draft' AND (
                   NEW.template IS DISTINCT FROM OLD.template OR NEW.locale IS DISTINCT FROM OLD.locale
                OR NEW.version IS DISTINCT FROM OLD.version OR NEW.text IS DISTINCT FROM OLD.text
                OR NEW.saved_by IS DISTINCT FROM OLD.saved_by OR NEW.saved_at IS DISTINCT FROM OLD.saved_at
                OR NEW.approved_by IS DISTINCT FROM OLD.approved_by OR NEW.approved_at IS DISTINCT FROM OLD.approved_at
                OR (OLD.status = 'retired' AND NEW.status <> 'retired')
                OR (OLD.status = 'approved' AND NEW.status NOT IN ('approved', 'retired'))) THEN
                RAISE EXCEPTION 'an approved template never changes; save a new version' USING ERRCODE = '23514';
              END IF;
              IF NEW.template IS DISTINCT FROM OLD.template OR NEW.locale IS DISTINCT FROM OLD.locale OR NEW.version IS DISTINCT FROM OLD.version THEN
                RAISE EXCEPTION 'a draft keeps its template, locale and version' USING ERRCODE = '23514';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION config.keep_message_template() FROM PUBLIC',
            <<<'SQL'
            CREATE TRIGGER keep_message_template BEFORE UPDATE ON config.message_templates
            FOR EACH ROW EXECUTE FUNCTION config.keep_message_template()
            SQL,

            <<<'SQL'
            CREATE FUNCTION config.save_message_template(p_template text, p_locale text, p_text text, p_source_ip inet)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              actor_role text;
              t config.message_templates;
            BEGIN
              IF config.message_template_variables(p_template) IS NULL THEN
                RAISE EXCEPTION 'no such template' USING ERRCODE = '22023';
              END IF;
              IF p_locale IS NULL OR p_locale NOT IN ('en', 'am', 'om', 'har') THEN
                RAISE EXCEPTION 'templates are in en, am, om or har' USING ERRCODE = '22023';
              END IF;
              IF actor IS NOT NULL AND config.staff_acts_for_locale('translator', p_locale) THEN
                actor_role := 'translator';
              ELSIF actor IS NOT NULL AND config.staff_acts_for_locale('language_reviewer', p_locale) THEN
                actor_role := 'language_reviewer';
              ELSIF actor IS NOT NULL AND p_locale = 'en' AND directory.staff_acts_as('content_owner') THEN
                actor_role := 'content_owner';
              ELSE
                RAISE EXCEPTION 'only a translator or language reviewer for %, or a content owner for English, saves its templates', p_locale
                  USING ERRCODE = '42501';
              END IF;
              IF p_text IS NULL OR NOT config.message_template_text_fits(p_template, btrim(p_text)) THEN
                RAISE EXCEPTION 'the text uses a variable this template does not have' USING ERRCODE = '22023';
              END IF;

              SELECT * INTO t FROM config.message_templates
              WHERE template = p_template AND locale = p_locale AND status = 'draft' FOR UPDATE;
              IF FOUND THEN
                UPDATE config.message_templates SET text = btrim(p_text), saved_by = actor, saved_at = now()
                WHERE id = t.id RETURNING * INTO t;
              ELSE
                PERFORM pg_advisory_xact_lock(hashtext('config.message_templates:' || p_template || ':' || p_locale));
                INSERT INTO config.message_templates (template, locale, version, text, saved_by)
                SELECT p_template, p_locale, coalesce(max(m.version), 0) + 1, btrim(p_text), actor
                FROM config.message_templates m WHERE m.template = p_template AND m.locale = p_locale
                RETURNING * INTO t;
              END IF;

              PERFORM audit.append('staff', actor, actor_role, 'config.message_template_saved', NULL,
                'config.message_templates:' || t.id::text,
                jsonb_build_object('template', p_template, 'locale', p_locale, 'version', t.version), p_source_ip);
              RETURN t.id;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION config.save_message_template(text, text, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION config.save_message_template(text, text, text, inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION config.approve_message_template(p_template text, p_locale text, p_source_ip inet)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              t config.message_templates;
            BEGIN
              IF actor IS NULL OR p_locale IS NULL OR NOT config.staff_acts_for_locale('language_reviewer', p_locale) THEN
                RAISE EXCEPTION 'only a language reviewer for % approves its templates', coalesce(p_locale, '?') USING ERRCODE = '42501';
              END IF;
              SELECT * INTO t FROM config.message_templates
              WHERE template = p_template AND locale = p_locale AND status = 'draft' FOR UPDATE;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no draft of this template in %', p_locale USING ERRCODE = 'P0002';
              END IF;
              IF t.saved_by = actor THEN
                RAISE EXCEPTION 'a reviewer cannot approve a draft they saved' USING ERRCODE = '42501';
              END IF;

              UPDATE config.message_templates SET status = 'retired', retired_at = now()
              WHERE template = p_template AND locale = p_locale AND status = 'approved';
              UPDATE config.message_templates SET status = 'approved', approved_by = actor, approved_at = now()
              WHERE id = t.id;

              PERFORM audit.append('staff', actor, 'language_reviewer', 'config.message_template_approved', NULL,
                'config.message_templates:' || t.id::text,
                jsonb_build_object('template', p_template, 'locale', p_locale, 'version', t.version), p_source_ip);
              RETURN t.id;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION config.approve_message_template(text, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION config.approve_message_template(text, text, inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION config.approved_message_template(p_template text, p_locale text) RETURNS text
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT m.text FROM config.message_templates m
              WHERE m.template = p_template AND m.locale = p_locale AND m.status = 'approved'
            $$
            SQL,
            "COMMENT ON FUNCTION config.approved_message_template(text, text) IS 'D08: the approved text of a template in a locale, or NULL (Q99).'",
            'REVOKE EXECUTE ON FUNCTION config.approved_message_template(text, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION config.approved_message_template(text, text) TO gms_staff, gms_worker',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION config.approved_message_template(text, text)',
            'DROP FUNCTION config.approve_message_template(text, text, inet)',
            'DROP FUNCTION config.save_message_template(text, text, text, inet)',
            'DROP TABLE config.message_templates',
            'DROP FUNCTION config.keep_message_template()',
            'DROP FUNCTION config.message_template_text_fits(text, text)',
            'DROP FUNCTION config.message_template_variables(text)',
        ]);
    }
};
