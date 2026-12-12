<?php

use App\Database\OwnerMigration;

/*
| AI suggestions and their governance (screen D15; issue #301;
| ADR-0012 rules 1, 5 and 7; data-model.md §3, ai.suggestions; Q111).
| No model is run here: the sidecar is a later step. This records what
| it suggests and what staff decide, so the rates can be watched per
| language before any capability is switched on.
|
| - ai.suggestions: one suggestion of one capability on one case, with the
|   model, its version, the hash of its input and its output. Its language
|   is the case's own language as the citizen chose it, never guessed
|   (ADR-0012 rule 5). Harari is never translated or transcribed by a
|   machine. Staff read the suggestions of the cases they see.
| - ai.record_suggestion(...): the worker records a suggestion, only while
|   that capability is switched on for that language (D13) and only on an
|   open case.
| - ai.decide_suggestion(id, decision, source_ip): a member of staff with
|   a case role who sees the case accepts or rejects it, once. AI suggests;
|   staff decide, and nothing is done for them here.
| - ai.ignore_unanswered_suggestions(older_than): the worker marks as
|   ignored the suggestions nobody decided, once the case is closed or the
|   suggestion is older than that.
| - ai.acceptance_rates(from, to): for an administrator or the DPO, the
|   counts per capability and language, with no case in them (D15).
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $capability = "CHECK (capability IN ('category', 'office', 'duplicate', 'spam', 'redaction', 'language_hint', 'translation', 'transcription'))";

        $this->run([
            <<<SQL
            CREATE TABLE ai.suggestions (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                case_id uuid NOT NULL REFERENCES cases.cases (id),
                capability text NOT NULL {$capability},
                locale text NOT NULL CHECK (locale IN ('har', 'om', 'am', 'en')),
                model text NOT NULL CHECK (char_length(model) BETWEEN 1 AND 200),
                model_version text NOT NULL CHECK (char_length(model_version) BETWEEN 1 AND 100),
                input_hash text NOT NULL CHECK (input_hash ~ '^[0-9a-f]{64}$'),
                output jsonb NOT NULL CHECK (jsonb_typeof(output) = 'object'),
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                decision text CHECK (decision IN ('accepted', 'rejected', 'ignored')),
                decided_by uuid REFERENCES access.staff_users (id),
                decided_at timestamptz,
                CONSTRAINT suggestions_decision_complete CHECK ((decision IS NULL) = (decided_at IS NULL)),
                CONSTRAINT suggestions_decided_by_staff CHECK ((decided_by IS NOT NULL) = (decision IS NOT NULL AND decision <> 'ignored')),
                CONSTRAINT suggestions_no_machine_harari CHECK (NOT (locale = 'har' AND capability IN ('translation', 'transcription')))
            )
            SQL,
            "COMMENT ON TABLE ai.suggestions IS 'D15: what the AI suggested on a case and what staff decided (ADR-0012; Q111). The language is the citizen''s own choice; no machine Harari.'",
            'CREATE INDEX suggestions_case_idx ON ai.suggestions (case_id)',
            'CREATE INDEX suggestions_created_idx ON ai.suggestions (created_at)',
            'CREATE INDEX suggestions_open_idx ON ai.suggestions (created_at) WHERE decision IS NULL',
            'ALTER TABLE ai.suggestions ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE ai.suggestions FORCE ROW LEVEL SECURITY',
            'CREATE POLICY case_visible ON ai.suggestions FOR SELECT TO gms_staff USING (EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = case_id))',
            'GRANT SELECT ON ai.suggestions TO gms_staff',

            // Decided once; nothing else changes and nothing is deleted.
            <<<'SQL'
            CREATE FUNCTION ai.guard_suggestion() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'suggestions are never deleted' USING ERRCODE = '55000';
              END IF;
              IF OLD.decision IS NOT NULL
                 OR (NEW.id, NEW.case_id, NEW.capability, NEW.locale, NEW.model, NEW.model_version, NEW.input_hash, NEW.output, NEW.created_at)
                    IS DISTINCT FROM (OLD.id, OLD.case_id, OLD.capability, OLD.locale, OLD.model, OLD.model_version, OLD.input_hash, OLD.output, OLD.created_at) THEN
                RAISE EXCEPTION 'a suggestion is only decided, and only once' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            'CREATE TRIGGER guard_suggestion BEFORE UPDATE OR DELETE ON ai.suggestions FOR EACH ROW EXECUTE FUNCTION ai.guard_suggestion()',

            <<<'SQL'
            CREATE FUNCTION ai.record_suggestion(p_case uuid, p_capability text, p_model text, p_model_version text,
                                                 p_input_hash text, p_output jsonb) RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases;
              made uuid;
            BEGIN
              SELECT * INTO c FROM cases.cases WHERE id = p_case;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'no_data_found';
              END IF;
              IF c.state = 'closed' OR c.tombstoned_at IS NOT NULL THEN
                RAISE EXCEPTION 'the case is closed' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;
              IF c.description_language IS NULL OR c.description_language NOT IN ('har', 'om', 'am', 'en') THEN
                RAISE EXCEPTION 'the case has no language of its own; nothing is guessed' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;
              IF c.description_language = 'har' AND p_capability IN ('translation', 'transcription') THEN
                RAISE EXCEPTION 'Harari goes to human translators only' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF NOT ai.capability_enabled(p_capability, c.description_language) THEN
                RAISE EXCEPTION 'the % capability is switched off for %', p_capability, c.description_language
                  USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              INSERT INTO ai.suggestions (case_id, capability, locale, model, model_version, input_hash, output)
              VALUES (p_case, p_capability, c.description_language, p_model, p_model_version, p_input_hash, p_output)
              RETURNING id INTO made;

              PERFORM audit.append('system', NULL, NULL, 'suggestion.created', p_case, 'ai.suggestions:' || made::text,
                jsonb_build_object('capability', p_capability, 'locale', c.description_language, 'model', p_model,
                  'model_version', p_model_version, 'input_hash', p_input_hash),
                NULL);

              RETURN made;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION ai.record_suggestion(uuid, text, text, text, text, jsonb) IS 'D15: the worker records a suggestion while its capability is on for the case''s language (ADR-0012; Q111).'",
            'REVOKE EXECUTE ON FUNCTION ai.record_suggestion(uuid, text, text, text, text, jsonb) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION ai.record_suggestion(uuid, text, text, text, text, jsonb) TO gms_worker',

            <<<'SQL'
            CREATE FUNCTION ai.decide_suggestion(p_suggestion uuid, p_decision text, p_source_ip inet) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              acting text;
              s ai.suggestions;
              c cases.cases;
            BEGIN
              acting := sla.staff_acts_as(ARRAY['case_officer', 'triage_officer', 'supervisor', 'independent_queue_handler',
                                                 'office_head', 'grievance_office_head', 'appellate_officer']);
              IF actor IS NULL OR acting IS NULL THEN
                RAISE EXCEPTION 'only staff with a case role decide on a suggestion' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF p_decision IS NULL OR p_decision NOT IN ('accepted', 'rejected') THEN
                RAISE EXCEPTION 'a suggestion is accepted or rejected' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              SELECT * INTO s FROM ai.suggestions WHERE id = p_suggestion FOR UPDATE;
              IF FOUND THEN
                SELECT * INTO c FROM cases.cases WHERE id = s.case_id;
              END IF;
              IF NOT FOUND OR NOT cases.staff_can_see(c) THEN
                RAISE EXCEPTION 'no such suggestion' USING ERRCODE = 'no_data_found';
              END IF;
              IF s.decision IS NOT NULL THEN
                RAISE EXCEPTION 'this suggestion was already decided' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              UPDATE ai.suggestions SET decision = p_decision, decided_by = actor, decided_at = clock_timestamp() WHERE id = s.id;

              PERFORM audit.append('staff', actor, acting, 'suggestion.decided', s.case_id, 'ai.suggestions:' || s.id::text,
                jsonb_build_object('capability', s.capability, 'locale', s.locale, 'decision', p_decision), p_source_ip);
            END
            $$
            SQL,
            "COMMENT ON FUNCTION ai.decide_suggestion(uuid, text, inet) IS 'D15: staff with a case role who see the case accept or reject a suggestion, once (ADR-0012; Q111).'",
            'REVOKE EXECUTE ON FUNCTION ai.decide_suggestion(uuid, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION ai.decide_suggestion(uuid, text, inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION ai.ignore_unanswered_suggestions(p_older_than interval) RETURNS integer
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              n integer;
            BEGIN
              IF p_older_than IS NULL OR p_older_than < interval '1 day' THEN
                RAISE EXCEPTION 'a suggestion is left at least a day before it counts as ignored' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              UPDATE ai.suggestions s SET decision = 'ignored', decided_at = clock_timestamp()
              FROM cases.cases c
              WHERE c.id = s.case_id AND s.decision IS NULL
                AND (c.state = 'closed' OR c.tombstoned_at IS NOT NULL OR s.created_at < clock_timestamp() - p_older_than);
              GET DIAGNOSTICS n = ROW_COUNT;

              RETURN n;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION ai.ignore_unanswered_suggestions(interval) IS 'D15: the worker marks undecided suggestions on closed cases, or older than the given time, as ignored (Q111).'",
            'REVOKE EXECUTE ON FUNCTION ai.ignore_unanswered_suggestions(interval) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION ai.ignore_unanswered_suggestions(interval) TO gms_worker',

            <<<'SQL'
            CREATE FUNCTION ai.acceptance_rates(p_from timestamptz, p_to timestamptz)
            RETURNS TABLE (capability text, locale text, suggestions integer, accepted integer, rejected integer, ignored integer, open integer)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF access.current_staff_id() IS NULL OR sla.staff_acts_as(ARRAY['administrator', 'dpo']) IS NULL THEN
                RAISE EXCEPTION 'only an administrator or the DPO sees the AI acceptance rates' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF p_from IS NULL OR p_to IS NULL OR p_to <= p_from OR p_to - p_from > interval '366 days' THEN
                RAISE EXCEPTION 'the period is a start before an end, at most a year apart' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              RETURN QUERY
                SELECT k.capability, l.locale,
                       count(s.id)::int,
                       count(s.id) FILTER (WHERE s.decision = 'accepted')::int,
                       count(s.id) FILTER (WHERE s.decision = 'rejected')::int,
                       count(s.id) FILTER (WHERE s.decision = 'ignored')::int,
                       count(s.id) FILTER (WHERE s.decision IS NULL)::int
                FROM unnest(ARRAY['category', 'office', 'duplicate', 'spam', 'redaction', 'language_hint', 'translation', 'transcription'])
                       WITH ORDINALITY AS k(capability, kn)
                CROSS JOIN unnest(ARRAY['har', 'om', 'am', 'en']) WITH ORDINALITY AS l(locale, ln)
                LEFT JOIN ai.suggestions s ON s.capability = k.capability AND s.locale = l.locale
                                          AND s.created_at >= p_from AND s.created_at < p_to
                WHERE NOT (l.locale = 'har' AND k.capability IN ('translation', 'transcription'))
                GROUP BY k.capability, k.kn, l.locale, l.ln
                ORDER BY k.kn, l.ln;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION ai.acceptance_rates(timestamptz, timestamptz) IS 'D15: suggestions per capability and language in a period and what became of them, with no case in them (ADR-0012 rule 7; Q111).'",
            'REVOKE EXECUTE ON FUNCTION ai.acceptance_rates(timestamptz, timestamptz) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION ai.acceptance_rates(timestamptz, timestamptz) TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION ai.acceptance_rates(timestamptz, timestamptz)',
            'DROP FUNCTION ai.ignore_unanswered_suggestions(interval)',
            'DROP FUNCTION ai.decide_suggestion(uuid, text, inet)',
            'DROP FUNCTION ai.record_suggestion(uuid, text, text, text, text, jsonb)',
            'DROP TABLE ai.suggestions',
            'DROP FUNCTION ai.guard_suggestion()',
        ]);
    }
};
