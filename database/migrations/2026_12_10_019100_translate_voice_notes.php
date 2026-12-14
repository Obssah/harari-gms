<?php

use App\Database\OwnerMigration;

/*
| Voice notes in the translator queue (ADR-0038 part c2; issue #973;
| Q287). Module M6, Lane 1.
|
| - cases.translation_requests.source_kind also takes 'voice_note', with
|   source_id the evidence item: a clean voice note on the case with a
|   safe copy, not shredded, on a case not tombstoned.
| - cases.request_translation gains p_spoken, the language the voice note
|   is spoken in, which the person asking names (a voice note has no
|   recorded language). It is required for a voice note and ignored for
|   text.
| - cases.translation_queue also lists open voice note requests, with no
|   text, and says each row's kind.
| - cases.submit_translation takes the written translation of a voice
|   note as of a text.
| - cases.open_voice_for_translation(request, ip): the translator of the
|   request's language, not excluded from the case, opens the voice
|   note's safe copy (never the original) while the request is open. Each
|   opening is a custody event 'viewed' and an audit event, as when an
|   officer views it.
| - down() puts the three functions and the check back as they were.
*/

return new class extends OwnerMigration
{
    /** The roles that ask for translations, as in 2026_12_10_005300. */
    private const REQUESTERS = "ARRAY['case_officer', 'supervisor', 'office_head', 'triage_officer', 'independent_queue_handler', 'appellate_officer', 'grievance_office_head']";

    public function up(): void
    {
        $this->asOwner();
        $requesters = self::REQUESTERS;

        $this->run([
            'ALTER TABLE cases.translation_requests DROP CONSTRAINT translation_requests_source_kind_check',
            "ALTER TABLE cases.translation_requests ADD CONSTRAINT translation_requests_source_kind_check CHECK (source_kind IN ('case_description', 'message', 'voice_note'))",
            "COMMENT ON TABLE cases.translation_requests IS 'Citizen text, or a citizen''s voice note, that staff asked to read in another language (i18n.md §3.1; Q66; ADR-0038; Q287). Open while done_at is null. Never granted to gms_citizen.'",

            // The voice note a request may be for: clean, with a safe copy, still there.
            <<<'SQL'
            CREATE FUNCTION cases.voice_note_to_translate(p_case uuid, p_source uuid) RETURNS evidence.evidence_items
            LANGUAGE sql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT e.* FROM evidence.evidence_items e
              JOIN cases.cases c ON c.id = e.case_id AND c.tombstoned_at IS NULL
              WHERE e.id = p_source AND e.case_id = p_case AND e.kind = 'voice_note' AND e.scan_status = 'clean'
                AND e.safe_object_key IS NOT NULL AND e.shredded_at IS NULL
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.voice_note_to_translate(uuid, uuid) FROM PUBLIC',

            // Whether what a request is for is still there to translate.
            <<<'SQL'
            CREATE FUNCTION cases.translation_source_present(p_case uuid, p_kind text, p_source uuid) RETURNS boolean
            LANGUAGE sql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT CASE WHEN p_kind = 'voice_note'
                THEN (cases.voice_note_to_translate(p_case, p_source)).id IS NOT NULL
                ELSE (SELECT t.body FROM cases.citizen_text(p_case, p_kind, p_source) t) IS NOT NULL
              END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.translation_source_present(uuid, text, uuid) FROM PUBLIC',

            'DROP FUNCTION cases.request_translation(uuid, text, uuid, text, inet)',
            <<<SQL
            CREATE FUNCTION cases.request_translation(p_case_id uuid, p_kind text, p_source_id uuid, p_target text, p_source_ip inet, p_spoken text DEFAULT NULL)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS \$\$
            DECLARE
              c cases.cases := sla.visible_case(p_case_id);
              actor_role text := sla.staff_acts_as({$requesters});
              src record;
              source_language text;
              request uuid;
            BEGIN
              IF actor_role IS NULL THEN
                RAISE EXCEPTION 'only the staff who handle cases ask for translations' USING ERRCODE = '42501';
              END IF;
              IF c.tombstoned_at IS NOT NULL THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'P0002';
              END IF;
              IF p_kind = 'voice_note' THEN
                IF (cases.voice_note_to_translate(c.id, p_source_id)).id IS NULL THEN
                  RAISE EXCEPTION 'no such voice note on this case' USING ERRCODE = 'P0002';
                END IF;
                IF p_spoken IS NULL OR p_spoken NOT IN ('har', 'om', 'am', 'en') THEN
                  RAISE EXCEPTION 'name the language spoken in the voice note: har, om, am or en' USING ERRCODE = '22023';
                END IF;
                source_language := p_spoken;
              ELSE
                SELECT * INTO src FROM cases.citizen_text(c.id, p_kind, p_source_id);
                IF src.body IS NULL THEN
                  RAISE EXCEPTION 'no such citizen text on this case' USING ERRCODE = 'P0002';
                END IF;
                IF src.language = 'und' THEN
                  RAISE EXCEPTION 'the text has no known language to translate from' USING ERRCODE = '55000';
                END IF;
                source_language := src.language;
              END IF;
              IF p_target IS NULL OR p_target NOT IN ('har', 'om', 'am', 'en') OR p_target = source_language THEN
                RAISE EXCEPTION 'translate into another of har, om, am or en' USING ERRCODE = '22023';
              END IF;
              IF EXISTS (SELECT 1 FROM cases.translation_requests r
                         WHERE r.source_kind = p_kind AND r.source_id = p_source_id AND r.target_locale = p_target) THEN
                RAISE EXCEPTION 'that translation is already asked for' USING ERRCODE = '55000';
              END IF;

              INSERT INTO cases.translation_requests (case_id, source_kind, source_id, source_language, target_locale, requested_by, requested_role)
              VALUES (c.id, p_kind, p_source_id, source_language, p_target, access.current_staff_id(), actor_role)
              RETURNING id INTO request;

              PERFORM audit.append('staff', access.current_staff_id(), actor_role, 'translation.requested', c.id,
                'cases.translation_requests:' || request::text,
                jsonb_build_object('from', source_language, 'to', p_target)
                  || CASE WHEN p_kind = 'voice_note' THEN jsonb_build_object('source', 'voice_note') ELSE '{}'::jsonb END,
                p_source_ip);
              RETURN request;
            END
            \$\$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.request_translation(uuid, text, uuid, text, inet, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.request_translation(uuid, text, uuid, text, inet, text) TO gms_staff',

            // The translator's queue: the text alone, or nothing but the kind for a voice note.
            'DROP FUNCTION cases.translation_queue()',
            <<<'SQL'
            CREATE FUNCTION cases.translation_queue()
            RETURNS TABLE (request_id uuid, source_language text, target_locale text, requested_at timestamptz, body text, source_kind text)
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT r.id, r.source_language, r.target_locale, r.requested_at, t.body, r.source_kind
              FROM cases.translation_requests r
              LEFT JOIN LATERAL cases.citizen_text(r.case_id, r.source_kind, r.source_id) t ON r.source_kind <> 'voice_note'
              WHERE r.done_at IS NULL
                AND cases.translation_source_present(r.case_id, r.source_kind, r.source_id)
                AND config.staff_acts_for_locale('translator', r.source_language)
                AND NOT EXISTS (SELECT 1 FROM cases.case_exclusions e
                                WHERE e.case_id = r.case_id AND e.staff_id = access.current_staff_id())
              ORDER BY r.requested_at, r.id
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.translation_queue() FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.translation_queue() TO gms_staff',

            self::submitTranslation('NOT cases.translation_source_present(r.case_id, r.source_kind, r.source_id)'),

            <<<'SQL'
            CREATE FUNCTION cases.open_voice_for_translation(p_request_id uuid, p_source_ip inet)
            RETURNS TABLE (object_key text, wrapped_dek text, mime_type text, sha256 bytea)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              r cases.translation_requests;
              e evidence.evidence_items;
              staff uuid := access.current_staff_id();
            BEGIN
              SELECT * INTO r FROM cases.translation_requests WHERE id = p_request_id;
              IF NOT FOUND OR staff IS NULL OR r.source_kind <> 'voice_note'
                 OR NOT config.staff_acts_for_locale('translator', r.source_language)
                 OR EXISTS (SELECT 1 FROM cases.case_exclusions x WHERE x.case_id = r.case_id AND x.staff_id = staff) THEN
                RAISE EXCEPTION 'no such translation request' USING ERRCODE = 'P0002';
              END IF;
              IF r.done_at IS NOT NULL THEN
                RAISE EXCEPTION 'the request is already translated' USING ERRCODE = '55000';
              END IF;
              e := cases.voice_note_to_translate(r.case_id, r.source_id);
              IF e.id IS NULL THEN
                RAISE EXCEPTION 'no such translation request' USING ERRCODE = 'P0002';
              END IF;

              INSERT INTO evidence.custody_events (evidence_id, event, actor_kind, actor_staff_id, reason)
              VALUES (e.id, 'viewed', 'staff', staff, 'translation');
              PERFORM audit.append('staff', staff, 'translator', 'evidence.viewed', e.case_id, 'evidence.evidence_items:' || e.id::text,
                jsonb_build_object('copy', 'safe', 'reason', 'translation', 'request', r.id::text), p_source_ip);
              RETURN QUERY SELECT e.safe_object_key, e.safe_wrapped_dek, e.safe_mime_type, e.safe_sha256;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.open_voice_for_translation(uuid, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.open_voice_for_translation(uuid, inet) TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();
        $requesters = self::REQUESTERS;

        $this->run([
            'DROP FUNCTION cases.open_voice_for_translation(uuid, inet)',
            self::submitTranslation('(SELECT t.body FROM cases.citizen_text(r.case_id, r.source_kind, r.source_id) t) IS NULL'),

            'DROP FUNCTION cases.translation_queue()',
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

            'DROP FUNCTION cases.request_translation(uuid, text, uuid, text, inet, text)',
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

            'DROP FUNCTION cases.translation_source_present(uuid, text, uuid)',
            'DROP FUNCTION cases.voice_note_to_translate(uuid, uuid)',
            "COMMENT ON TABLE cases.translation_requests IS 'Citizen text that staff asked to read in another language (i18n.md §3.1; Q66). Open while done_at is null. Never granted to gms_citizen.'",
            'ALTER TABLE cases.translation_requests DROP CONSTRAINT translation_requests_source_kind_check',
            "ALTER TABLE cases.translation_requests ADD CONSTRAINT translation_requests_source_kind_check CHECK (source_kind IN ('case_description', 'message'))",
        ]);
    }

    /** cases.submit_translation as in 2026_12_10_005300, with $gone as the test that the source is no longer there. */
    private static function submitTranslation(string $gone): string
    {
        return <<<SQL
            CREATE OR REPLACE FUNCTION cases.submit_translation(p_request_id uuid, p_text text, p_source_ip inet) RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS \$\$
            DECLARE
              r cases.translation_requests;
              translation uuid;
            BEGIN
              SELECT * INTO r FROM cases.translation_requests WHERE id = p_request_id FOR UPDATE;
              IF NOT FOUND OR NOT config.staff_acts_for_locale('translator', r.source_language)
                 OR EXISTS (SELECT 1 FROM cases.case_exclusions e WHERE e.case_id = r.case_id AND e.staff_id = access.current_staff_id())
                 OR {$gone} THEN
                RAISE EXCEPTION 'no such translation request' USING ERRCODE = 'P0002';
              END IF;
              IF r.done_at IS NOT NULL THEN
                RAISE EXCEPTION 'the request is already translated' USING ERRCODE = '55000';
              END IF;
              IF p_text IS NULL OR char_length(btrim(p_text, E' \\t\\r\\n')) NOT BETWEEN 1 AND 20000 THEN
                RAISE EXCEPTION 'a translation has 1 to 20000 characters' USING ERRCODE = '22023';
              END IF;

              INSERT INTO cases.case_text_translations (request_id, case_id, text, translated_by)
              VALUES (r.id, r.case_id, btrim(p_text, E' \\t\\r\\n'), access.current_staff_id())
              RETURNING id INTO translation;
              UPDATE cases.translation_requests SET done_at = clock_timestamp() WHERE id = r.id;

              PERFORM audit.append('staff', access.current_staff_id(), 'translator', 'translation.submitted', r.case_id,
                'cases.case_text_translations:' || translation::text,
                jsonb_build_object('from', r.source_language, 'to', r.target_locale), p_source_ip);
              RETURN translation;
            END
            \$\$
            SQL;
    }
};
