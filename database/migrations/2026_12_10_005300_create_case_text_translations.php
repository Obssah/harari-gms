<?php

use App\Database\OwnerMigration;

/*
| Translations of citizen text for staff (issue #196; i18n.md §3.1;
| data-model.md §3.1 case_text_translations; staff-console-map.md
| RequestTranslation and the Translation requests tab; A19; Q66).
| Module M3, Lane 2.
|
| - cases.translation_requests: case staff ask for a citizen's text (the
|   case description or a citizen message) in another language. One
|   request per text and target language.
| - cases.case_text_translations: the translation, made by a person.
|   method is 'human' only (A19: only people translate in the MVP).
|   The original is never changed; the translation is a separate row,
|   saying who made it. The text is cleared at the tombstone (#84).
| - cases.request_translation(case, kind, source, target, ip), for
|   gms_staff: the case-handling roles of internal notes (Q63), on a case
|   they can see. The text's language must be known (not und).
| - cases.translation_queue(), for gms_staff: the open requests whose
|   source language the person translates (a translator for that locale),
|   with the text alone: no case reference, filer or other content (Q66).
|   A translator excluded from the case never sees its requests.
| - cases.submit_translation(request, text, ip): the translator closes the
|   request with the translation (1 to 20000 characters).
| - Audited as translation.requested and translation.submitted, with no
|   text. Staff read translations through RLS, on cases they can see.
*/

return new class extends OwnerMigration
{
    /** The roles that ask for translations: those that write internal notes (Q63, Q66). */
    private const REQUESTERS = "ARRAY['case_officer', 'supervisor', 'office_head', 'triage_officer', 'independent_queue_handler', 'appellate_officer', 'grievance_office_head']";

    public function up(): void
    {
        $this->asOwner();
        $requesters = self::REQUESTERS;

        $this->run([
            <<<'SQL'
            CREATE TABLE cases.translation_requests (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                case_id uuid NOT NULL REFERENCES cases.cases (id),
                source_kind text NOT NULL CHECK (source_kind IN ('case_description', 'message')),
                source_id uuid NOT NULL,
                source_language text NOT NULL CHECK (source_language IN ('har', 'om', 'am', 'en')),
                target_locale text NOT NULL CHECK (target_locale IN ('har', 'om', 'am', 'en')),
                requested_by uuid NOT NULL REFERENCES access.staff_users (id),
                requested_role text NOT NULL,
                requested_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                done_at timestamptz,
                UNIQUE (source_kind, source_id, target_locale),
                CONSTRAINT translation_requests_other_language CHECK (target_locale <> source_language),
                CONSTRAINT translation_requests_description_of_case CHECK (source_kind <> 'case_description' OR source_id = case_id),
                CONSTRAINT translation_requests_done_after CHECK (done_at IS NULL OR done_at >= requested_at)
            )
            SQL,
            "COMMENT ON TABLE cases.translation_requests IS 'Citizen text that staff asked to read in another language (i18n.md §3.1; Q66). Open while done_at is null. Never granted to gms_citizen.'",
            'CREATE INDEX translation_requests_open_idx ON cases.translation_requests (source_language, requested_at) WHERE done_at IS NULL',
            'CREATE INDEX translation_requests_case_idx ON cases.translation_requests (case_id)',

            <<<'SQL'
            CREATE TABLE cases.case_text_translations (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                request_id uuid NOT NULL UNIQUE REFERENCES cases.translation_requests (id),
                case_id uuid NOT NULL REFERENCES cases.cases (id),
                text text CHECK (text IS NULL OR char_length(btrim(text, E' \t\r\n')) BETWEEN 1 AND 20000),
                method text NOT NULL DEFAULT 'human' CHECK (method = 'human'),
                translated_by uuid NOT NULL REFERENCES access.staff_users (id),
                created_at timestamptz NOT NULL DEFAULT clock_timestamp()
            )
            SQL,
            "COMMENT ON TABLE cases.case_text_translations IS 'Human translations of citizen text for staff (i18n.md §3.1; A19). Never overwrite the original. The text is cleared when the case is tombstoned. Never granted to gms_citizen.'",
            'CREATE INDEX case_text_translations_case_idx ON cases.case_text_translations (case_id)',

            // A request only closes, once; a translation never changes but
            // for its text going at the tombstone. Neither is deleted.
            <<<'SQL'
            CREATE FUNCTION cases.guard_translation() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'translations and their requests are never deleted' USING ERRCODE = '55000';
              END IF;
              IF TG_TABLE_NAME = 'translation_requests' THEN
                IF (NEW.id, NEW.case_id, NEW.source_kind, NEW.source_id, NEW.source_language, NEW.target_locale,
                    NEW.requested_by, NEW.requested_role, NEW.requested_at)
                     IS DISTINCT FROM (OLD.id, OLD.case_id, OLD.source_kind, OLD.source_id, OLD.source_language, OLD.target_locale,
                    OLD.requested_by, OLD.requested_role, OLD.requested_at)
                   OR OLD.done_at IS NOT NULL OR NEW.done_at IS NULL THEN
                  RAISE EXCEPTION 'a translation request only closes, once' USING ERRCODE = '55000';
                END IF;
                RETURN NEW;
              END IF;
              IF (NEW.id, NEW.request_id, NEW.case_id, NEW.method, NEW.translated_by, NEW.created_at)
                   IS DISTINCT FROM (OLD.id, OLD.request_id, OLD.case_id, OLD.method, OLD.translated_by, OLD.created_at)
                 OR (NEW.text IS NOT NULL AND NEW.text IS DISTINCT FROM OLD.text) THEN
                RAISE EXCEPTION 'translations are never changed' USING ERRCODE = '55000';
              END IF;
              IF NEW.text IS NULL AND OLD.text IS NOT NULL
                 AND NOT EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = NEW.case_id AND c.tombstoned_at IS NOT NULL) THEN
                RAISE EXCEPTION 'a translation goes only at the tombstone' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            'CREATE TRIGGER guard_translation_request BEFORE UPDATE OR DELETE ON cases.translation_requests FOR EACH ROW EXECUTE FUNCTION cases.guard_translation()',
            'CREATE TRIGGER guard_translation BEFORE UPDATE OR DELETE ON cases.case_text_translations FOR EACH ROW EXECUTE FUNCTION cases.guard_translation()',

            <<<'SQL'
            CREATE FUNCTION cases.translations_tombstoned() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              UPDATE cases.case_text_translations SET text = NULL WHERE case_id = NEW.id AND text IS NOT NULL;
              RETURN NULL;
            END
            $$
            SQL,
            <<<'SQL'
            CREATE TRIGGER translations_tombstone AFTER UPDATE OF tombstoned_at ON cases.cases FOR EACH ROW
            WHEN (OLD.tombstoned_at IS NULL AND NEW.tombstoned_at IS NOT NULL)
            EXECUTE FUNCTION cases.translations_tombstoned()
            SQL,

            // The citizen text a request is for, with its language: null
            // once gone (the tombstone) or when it is no citizen text.
            <<<'SQL'
            CREATE FUNCTION cases.citizen_text(p_case uuid, p_kind text, p_source uuid, OUT body text, OUT language text)
            LANGUAGE sql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT c.description, c.description_language FROM cases.cases c
                WHERE p_kind = 'case_description' AND c.id = p_case AND p_source = p_case
              UNION ALL
              SELECT m.body, m.language FROM messaging.messages m
                WHERE p_kind = 'message' AND m.id = p_source AND m.case_id = p_case AND m.author_kind = 'citizen'
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.citizen_text(uuid, text, uuid) FROM PUBLIC',

            <<<SQL
            CREATE FUNCTION cases.request_translation(p_case_id uuid, p_kind text, p_source_id uuid, p_target text, p_source_ip inet)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS \$\$
            DECLARE
              c cases.cases := sla.visible_case(p_case_id);
              actor_role text := sla.staff_acts_as({$requesters});
              src record;
              request uuid;
            BEGIN
              IF actor_role IS NULL THEN
                RAISE EXCEPTION 'only the staff who handle cases ask for translations' USING ERRCODE = '42501';
              END IF;
              IF c.tombstoned_at IS NOT NULL THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'P0002';
              END IF;
              SELECT * INTO src FROM cases.citizen_text(c.id, p_kind, p_source_id);
              IF src.body IS NULL THEN
                RAISE EXCEPTION 'no such citizen text on this case' USING ERRCODE = 'P0002';
              END IF;
              IF src.language = 'und' THEN
                RAISE EXCEPTION 'the text has no known language to translate from' USING ERRCODE = '55000';
              END IF;
              IF p_target IS NULL OR p_target NOT IN ('har', 'om', 'am', 'en') OR p_target = src.language THEN
                RAISE EXCEPTION 'translate into another of har, om, am or en' USING ERRCODE = '22023';
              END IF;
              IF EXISTS (SELECT 1 FROM cases.translation_requests r
                         WHERE r.source_kind = p_kind AND r.source_id = p_source_id AND r.target_locale = p_target) THEN
                RAISE EXCEPTION 'that translation is already asked for' USING ERRCODE = '55000';
              END IF;

              INSERT INTO cases.translation_requests (case_id, source_kind, source_id, source_language, target_locale, requested_by, requested_role)
              VALUES (c.id, p_kind, p_source_id, src.language, p_target, access.current_staff_id(), actor_role)
              RETURNING id INTO request;

              PERFORM audit.append('staff', access.current_staff_id(), actor_role, 'translation.requested', c.id,
                'cases.translation_requests:' || request::text,
                jsonb_build_object('from', src.language, 'to', p_target), p_source_ip);
              RETURN request;
            END
            \$\$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.request_translation(uuid, text, uuid, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.request_translation(uuid, text, uuid, text, inet) TO gms_staff',

            // The translator's queue: the text alone, oldest first.
            <<<'SQL'
            CREATE FUNCTION cases.translation_queue()
            RETURNS TABLE (request_id uuid, source_language text, target_locale text, requested_at timestamptz, body text)
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT r.id, r.source_language, r.target_locale, r.requested_at, t.body
              FROM cases.translation_requests r
              CROSS JOIN LATERAL cases.citizen_text(r.case_id, r.source_kind, r.source_id) t
              WHERE r.done_at IS NULL
                AND t.body IS NOT NULL
                AND config.staff_acts_for_locale('translator', r.source_language)
                AND NOT EXISTS (SELECT 1 FROM cases.case_exclusions e
                                WHERE e.case_id = r.case_id AND e.staff_id = access.current_staff_id())
              ORDER BY r.requested_at, r.id
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.translation_queue() FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.translation_queue() TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION cases.submit_translation(p_request_id uuid, p_text text, p_source_ip inet) RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              r cases.translation_requests;
              translation uuid;
            BEGIN
              SELECT * INTO r FROM cases.translation_requests WHERE id = p_request_id FOR UPDATE;
              IF NOT FOUND OR NOT config.staff_acts_for_locale('translator', r.source_language)
                 OR EXISTS (SELECT 1 FROM cases.case_exclusions e WHERE e.case_id = r.case_id AND e.staff_id = access.current_staff_id())
                 OR (SELECT t.body FROM cases.citizen_text(r.case_id, r.source_kind, r.source_id) t) IS NULL THEN
                RAISE EXCEPTION 'no such translation request' USING ERRCODE = 'P0002';
              END IF;
              IF r.done_at IS NOT NULL THEN
                RAISE EXCEPTION 'the request is already translated' USING ERRCODE = '55000';
              END IF;
              IF p_text IS NULL OR char_length(btrim(p_text, E' \t\r\n')) NOT BETWEEN 1 AND 20000 THEN
                RAISE EXCEPTION 'a translation has 1 to 20000 characters' USING ERRCODE = '22023';
              END IF;

              INSERT INTO cases.case_text_translations (request_id, case_id, text, translated_by)
              VALUES (r.id, r.case_id, btrim(p_text, E' \t\r\n'), access.current_staff_id())
              RETURNING id INTO translation;
              UPDATE cases.translation_requests SET done_at = clock_timestamp() WHERE id = r.id;

              PERFORM audit.append('staff', access.current_staff_id(), 'translator', 'translation.submitted', r.case_id,
                'cases.case_text_translations:' || translation::text,
                jsonb_build_object('from', r.source_language, 'to', r.target_locale), p_source_ip);
              RETURN translation;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.submit_translation(uuid, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.submit_translation(uuid, text, inet) TO gms_staff',

            'ALTER TABLE cases.translation_requests ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE cases.translation_requests FORCE ROW LEVEL SECURITY',
            'CREATE POLICY case_visible ON cases.translation_requests FOR SELECT TO gms_staff USING (EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = case_id))',
            'GRANT SELECT ON cases.translation_requests TO gms_staff',
            'ALTER TABLE cases.case_text_translations ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE cases.case_text_translations FORCE ROW LEVEL SECURITY',
            'CREATE POLICY case_visible ON cases.case_text_translations FOR SELECT TO gms_staff USING (EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = case_id))',
            'GRANT SELECT ON cases.case_text_translations TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION cases.submit_translation(uuid, text, inet)',
            'DROP FUNCTION cases.translation_queue()',
            'DROP FUNCTION cases.request_translation(uuid, text, uuid, text, inet)',
            'DROP FUNCTION cases.citizen_text(uuid, text, uuid)',
            'DROP TRIGGER translations_tombstone ON cases.cases',
            'DROP FUNCTION cases.translations_tombstoned()',
            'DROP TABLE cases.case_text_translations',
            'DROP TABLE cases.translation_requests',
            'DROP FUNCTION cases.guard_translation()',
        ]);
    }
};
