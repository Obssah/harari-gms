<?php

use App\Database\OwnerMigration;

/*
| Closing a case early, with what the citizen is told (T4; issue #270;
| domain-model.md T4; staff-console-map.md C06; notifications.md §2;
| sla-escalation.md §5 rule 6; Q101). Module M3, Lane 1.
|
| - cases.early_closures: one row per T4, kept with the case: the
|   closure reason, the reason code, the referral from the directory
|   (required for redirected, never for not_accepted), what the citizen
|   is told and its language (the case's; required for not_accepted,
|   optional for redirected), who closed it and when. Never changed;
|   the explanation is cleared when the case is tombstoned.
| - cases.close_early(case, role, closure reason, reason code, referral
|   code, explanation, ip), for gms_staff: T4 and its row in one call,
|   and a case.closed_early audit event naming the referral.
| - A deferred constraint trigger refuses, at commit, a case closed as
|   redirected or not_accepted without its row, so T4 through
|   cases.staff_transition alone no longer commits (as T11, #236).
| - citizen.case_view takes the answer's locales and also returns, while
|   the case stays closed early, the reason code, the explanation and
|   its language, and the referral (code, kind, name, contact and
|   opening hours, translated as in citizen.referral_destinations).
|   Never who closed it.
|
| down() puts back citizen.case_view of 2026_12_10_007400, byte for byte.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE cases.early_closures (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                case_id uuid NOT NULL REFERENCES cases.cases (id),
                closure_reason text NOT NULL CHECK (closure_reason IN ('redirected', 'not_accepted')),
                reason_code text NOT NULL CHECK (reason_code ~ '^[a-z][a-z0-9_]{0,63}$'),
                referral_destination_id uuid REFERENCES directory.referral_destinations (id),
                citizen_explanation text
                    CONSTRAINT early_closures_explanation_length CHECK (char_length(btrim(citizen_explanation, E' \t\r\n')) BETWEEN 1 AND 4000),
                explanation_locale text
                    CONSTRAINT early_closures_explanation_locale CHECK (explanation_locale IN ('har', 'om', 'am', 'en')),
                closed_by uuid NOT NULL REFERENCES access.staff_users (id),
                closed_at timestamptz NOT NULL,
                CONSTRAINT early_closures_one_per_closure UNIQUE (case_id, closed_at),
                CONSTRAINT early_closures_referral CHECK ((closure_reason = 'redirected') = (referral_destination_id IS NOT NULL)),
                CONSTRAINT early_closures_explanation_together CHECK ((citizen_explanation IS NULL) = (explanation_locale IS NULL))
            )
            SQL,
            "COMMENT ON TABLE cases.early_closures IS 'T4: why a case was closed early, the referral and what the citizen is told (Q101). Written only by cases.close_early.'",
            "COMMENT ON COLUMN cases.early_closures.citizen_explanation IS 'What the citizen is told, in explanation_locale, the case language. Cleared at the tombstone.'",
            'ALTER TABLE cases.early_closures ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE cases.early_closures FORCE ROW LEVEL SECURITY',
            <<<'SQL'
            CREATE POLICY staff_read ON cases.early_closures FOR SELECT TO gms_staff
                USING (EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = early_closures.case_id))
            SQL,
            'GRANT SELECT ON cases.early_closures TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION cases.guard_early_closures() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              -- Cleared at the tombstone; nothing else changes.
              IF NEW.citizen_explanation IS NULL AND NEW.explanation_locale IS NULL
                 AND (NEW.id, NEW.case_id, NEW.closure_reason, NEW.reason_code, NEW.referral_destination_id, NEW.closed_by, NEW.closed_at)
                     IS NOT DISTINCT FROM (OLD.id, OLD.case_id, OLD.closure_reason, OLD.reason_code, OLD.referral_destination_id, OLD.closed_by, OLD.closed_at)
                 AND EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = NEW.case_id AND c.tombstoned_at IS NOT NULL) THEN
                RETURN NEW;
              END IF;
              RAISE EXCEPTION 'an early closure is never changed' USING ERRCODE = '55000';
            END
            $$
            SQL,
            'CREATE TRIGGER guard_early_closures BEFORE UPDATE ON cases.early_closures FOR EACH ROW EXECUTE FUNCTION cases.guard_early_closures()',

            <<<'SQL'
            CREATE FUNCTION cases.require_early_closure() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF EXISTS (
                SELECT 1 FROM cases.cases c
                WHERE c.id = NEW.id AND c.state = 'closed' AND c.closure_reason IN ('redirected', 'not_accepted')
                  AND NOT EXISTS (SELECT 1 FROM cases.early_closures e WHERE e.case_id = c.id AND e.closed_at = c.closed_at)) THEN
                RAISE EXCEPTION 'a case closed early says why: use cases.close_early' USING ERRCODE = 'check_violation';
              END IF;
              RETURN NULL;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.require_early_closure() FROM PUBLIC',
            <<<'SQL'
            CREATE CONSTRAINT TRIGGER cases_closed_early_say_why AFTER UPDATE OF state ON cases.cases
            DEFERRABLE INITIALLY DEFERRED FOR EACH ROW
            WHEN (NEW.state = 'closed' AND NEW.closure_reason IN ('redirected', 'not_accepted'))
            EXECUTE FUNCTION cases.require_early_closure()
            SQL,

            <<<'SQL'
            CREATE FUNCTION cases.early_closures_tombstoned() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              UPDATE cases.early_closures SET citizen_explanation = NULL, explanation_locale = NULL
              WHERE case_id = NEW.id AND citizen_explanation IS NOT NULL;
              RETURN NULL;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.early_closures_tombstoned() FROM PUBLIC',
            <<<'SQL'
            CREATE TRIGGER early_closures_tombstone AFTER UPDATE OF tombstoned_at ON cases.cases FOR EACH ROW
            WHEN (OLD.tombstoned_at IS NULL AND NEW.tombstoned_at IS NOT NULL)
            EXECUTE FUNCTION cases.early_closures_tombstoned()
            SQL,

            <<<'SQL'
            CREATE FUNCTION cases.close_early(
              p_case_id uuid, p_role text, p_closure_reason text, p_reason_code text, p_referral_code text,
              p_explanation text, p_source_ip inet
            ) RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases;
              referral uuid;
              explanation text := nullif(btrim(p_explanation, E' \t\r\n'), '');
              closure uuid;
            BEGIN
              -- Visibility, role, state, reason code and closure reason: as every transition.
              PERFORM cases.staff_transition(p_case_id, 'close_early', p_role, p_reason_code, p_closure_reason, NULL, NULL, p_source_ip);
              SELECT * INTO c FROM cases.cases WHERE id = p_case_id;

              IF c.closure_reason = 'redirected' THEN
                SELECT r.id INTO referral FROM directory.referral_destinations r WHERE r.code = p_referral_code AND r.active;
                IF referral IS NULL THEN
                  RAISE EXCEPTION 'a redirected case names an active referral from the directory' USING ERRCODE = 'invalid_parameter_value';
                END IF;
              ELSIF p_referral_code IS NOT NULL THEN
                RAISE EXCEPTION 'only a redirected case has a referral' USING ERRCODE = 'invalid_parameter_value';
              ELSIF explanation IS NULL THEN
                RAISE EXCEPTION 'a case not accepted says why, to the citizen' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF char_length(explanation) > 4000 THEN
                RAISE EXCEPTION 'the explanation to the citizen is 1 to 4000 characters' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF explanation IS NOT NULL AND c.locale IS NULL THEN
                RAISE EXCEPTION 'the case has no language to explain the closure in' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              INSERT INTO cases.early_closures (case_id, closure_reason, reason_code, referral_destination_id,
                                                citizen_explanation, explanation_locale, closed_by, closed_at)
              VALUES (c.id, c.closure_reason, p_reason_code, referral,
                      explanation, CASE WHEN explanation IS NOT NULL THEN c.locale END, access.current_staff_id(), c.closed_at)
              RETURNING id INTO closure;

              PERFORM audit.append('staff', access.current_staff_id(), p_role, 'case.closed_early', c.id,
                'cases.early_closures:' || closure,
                jsonb_build_object('closure_reason', c.closure_reason, 'reason_code', p_reason_code, 'referral', p_referral_code,
                                   'explained', explanation IS NOT NULL),
                p_source_ip);
              RETURN closure;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION cases.close_early(uuid, text, text, text, text, text, inet) IS 'T4 with the referral or what the citizen is told (Q101).'",
            'REVOKE EXECUTE ON FUNCTION cases.close_early(uuid, text, text, text, text, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.close_early(uuid, text, text, text, text, text, inet) TO gms_staff',

            'DROP FUNCTION citizen.case_view(uuid, text)',
            <<<'SQL'
            CREATE FUNCTION citizen.case_view(p_case_id uuid, p_proof text, p_locales text[] DEFAULT '{}')
            RETURNS TABLE (reference text, public_stage text, public_note text, closure_reason text, stage_since timestamptz, expected_by date,
                           interim_reason text, interim_explanation text, interim_language text, interim_new_date date,
                           appeal_decision text, appeal_reasons text, appeal_reasons_language text, appeal_decided_on date,
                           resolution_outcome text, resolution_explanation text, resolution_language text, resolution_corrective_action text,
                           resolved_on date,
                           early_reason_code text, early_explanation text, early_language text,
                           referral_code text, referral_kind text, referral_name text, referral_name_lang text,
                           referral_contact text, referral_hours text, referral_hours_lang text)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases;
              shown cases.cases;
              k sla.case_clocks;
              r sla.interim_replies;
              a cases.appeals;
              p cases.resolution_proposals;
              e cases.early_closures;
              d directory.referral_destinations;
            BEGIN
              IF identity.check_proof(p_proof, p_case_id) IS NULL THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'no_data_found';
              END IF;

              SELECT * INTO c FROM cases.cases WHERE id = p_case_id;
              shown := c;
              IF c.closure_reason = 'merged' THEN
                SELECT * INTO shown FROM cases.cases WHERE id = c.primary_case_id;
              END IF;

              SELECT * INTO k FROM sla.case_clocks
                WHERE case_id = shown.id AND kind = 'resolution' AND stopped_at IS NULL;
              -- The latest: the one waiting for approval (at most one per
              -- clock), else the one with the newest extension.
              SELECT * INTO r FROM sla.interim_replies i
                WHERE i.clock_id = k.id
                ORDER BY (SELECT x.seq FROM sla.extensions x WHERE x.interim_reply_id = i.id) DESC NULLS FIRST
                LIMIT 1;
              -- The filer's own appeal, once decided (issue #176). Never the officer.
              SELECT * INTO a FROM cases.appeals WHERE case_id = c.id AND decided_at IS NOT NULL;
              -- The filer's own approved resolution, while it stands: resolved,
              -- under appeal, closed after it, or after a dismissed appeal
              -- (issue #238). Never who proposed or approved it, nor the root cause.
              IF c.state IN ('resolved', 'appeal') OR (c.state = 'closed' AND c.closure_reason IN ('resolved', 'appeal_dismissed')) THEN
                SELECT * INTO p FROM cases.resolution_proposals
                  WHERE case_id = c.id AND decision = 'approved'
                  ORDER BY decided_at DESC, id DESC LIMIT 1;
              END IF;
              -- Why the case was closed early, while it stays so closed
              -- (issue #270): the reason code, the explanation and the
              -- referral, in the answer's language. Never who closed it.
              IF c.state = 'closed' AND c.closure_reason IN ('redirected', 'not_accepted') THEN
                SELECT * INTO e FROM cases.early_closures WHERE case_id = c.id AND closed_at = c.closed_at;
                SELECT * INTO d FROM directory.referral_destinations WHERE id = e.referral_destination_id;
              END IF;

              RETURN QUERY SELECT
                c.reference,
                cases.public_stage(shown.state),
                CASE shown.state
                  WHEN 'awaiting_citizen' THEN 'information_needed'
                  WHEN 'on_hold' THEN 'paused'
                END,
                shown.closure_reason,
                shown.state_changed_at,
                CASE WHEN k.id IS NOT NULL THEN sla.local_day(sla.clock_due_at(k, now())) END,
                r.reason_code,
                r.explanation,
                r.explanation_language,
                r.new_due_date,
                a.decision,
                a.decision_reasons,
                CASE WHEN a.decision_reasons IS NOT NULL THEN a.decision_language END,
                sla.local_day(a.decided_at),
                p.outcome_code,
                p.citizen_explanation,
                p.explanation_locale,
                p.corrective_action,
                sla.local_day(p.decided_at),
                e.reason_code,
                e.citizen_explanation,
                e.explanation_locale,
                d.code,
                d.kind,
                n.text,
                n.lang,
                d.contact,
                h.text,
                h.lang
              FROM config.translated('directory.referral_destinations', d.id, 'name', d.name, p_locales) n,
                   config.translated('directory.referral_destinations', d.id, 'hours', d.hours, p_locales) h;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.case_view(uuid, text, text[]) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.case_view(uuid, text, text[]) TO gms_citizen',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION citizen.case_view(uuid, text, text[])',
            <<<'SQL'
            CREATE FUNCTION citizen.case_view(p_case_id uuid, p_proof text)
            RETURNS TABLE (reference text, public_stage text, public_note text, closure_reason text, stage_since timestamptz, expected_by date,
                           interim_reason text, interim_explanation text, interim_language text, interim_new_date date,
                           appeal_decision text, appeal_reasons text, appeal_reasons_language text, appeal_decided_on date,
                           resolution_outcome text, resolution_explanation text, resolution_language text, resolution_corrective_action text,
                           resolved_on date)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases;
              shown cases.cases;
              k sla.case_clocks;
              r sla.interim_replies;
              a cases.appeals;
              p cases.resolution_proposals;
            BEGIN
              IF identity.check_proof(p_proof, p_case_id) IS NULL THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'no_data_found';
              END IF;

              SELECT * INTO c FROM cases.cases WHERE id = p_case_id;
              shown := c;
              IF c.closure_reason = 'merged' THEN
                SELECT * INTO shown FROM cases.cases WHERE id = c.primary_case_id;
              END IF;

              SELECT * INTO k FROM sla.case_clocks
                WHERE case_id = shown.id AND kind = 'resolution' AND stopped_at IS NULL;
              -- The latest: the one waiting for approval (at most one per
              -- clock), else the one with the newest extension.
              SELECT * INTO r FROM sla.interim_replies i
                WHERE i.clock_id = k.id
                ORDER BY (SELECT x.seq FROM sla.extensions x WHERE x.interim_reply_id = i.id) DESC NULLS FIRST
                LIMIT 1;
              -- The filer's own appeal, once decided (issue #176). Never the officer.
              SELECT * INTO a FROM cases.appeals WHERE case_id = c.id AND decided_at IS NOT NULL;
              -- The filer's own approved resolution, while it stands: resolved,
              -- under appeal, closed after it, or after a dismissed appeal
              -- (issue #238). Never who proposed or approved it, nor the root cause.
              IF c.state IN ('resolved', 'appeal') OR (c.state = 'closed' AND c.closure_reason IN ('resolved', 'appeal_dismissed')) THEN
                SELECT * INTO p FROM cases.resolution_proposals
                  WHERE case_id = c.id AND decision = 'approved'
                  ORDER BY decided_at DESC, id DESC LIMIT 1;
              END IF;

              RETURN QUERY SELECT
                c.reference,
                cases.public_stage(shown.state),
                CASE shown.state
                  WHEN 'awaiting_citizen' THEN 'information_needed'
                  WHEN 'on_hold' THEN 'paused'
                END,
                shown.closure_reason,
                shown.state_changed_at,
                CASE WHEN k.id IS NOT NULL THEN sla.local_day(sla.clock_due_at(k, now())) END,
                r.reason_code,
                r.explanation,
                r.explanation_language,
                r.new_due_date,
                a.decision,
                a.decision_reasons,
                CASE WHEN a.decision_reasons IS NOT NULL THEN a.decision_language END,
                sla.local_day(a.decided_at),
                p.outcome_code,
                p.citizen_explanation,
                p.explanation_locale,
                p.corrective_action,
                sla.local_day(p.decided_at);
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.case_view(uuid, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.case_view(uuid, text) TO gms_citizen',

            'DROP FUNCTION cases.close_early(uuid, text, text, text, text, text, inet)',
            'DROP TRIGGER early_closures_tombstone ON cases.cases',
            'DROP FUNCTION cases.early_closures_tombstoned()',
            'DROP TRIGGER cases_closed_early_say_why ON cases.cases',
            'DROP FUNCTION cases.require_early_closure()',
            'DROP TABLE cases.early_closures',
            'DROP FUNCTION cases.guard_early_closures()',
        ]);
    }
};
