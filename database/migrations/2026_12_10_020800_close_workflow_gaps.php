<?php

use App\Database\OwnerMigration;

/*
| Three gaps the workflow checklist found (docs/02-design/workflow-checklist.md,
| "Differences found" 4, 10 and 14; issue #1169). Module M3 and M2, Lane 1.
|
| - T2, T3 and T4 for the independent queue. A senior-official case is seen
|   only through an independent-queue assignment (cases.staff_can_see), and
|   only the triage officer could start triage, route or close early. So a
|   case marked senior_official before routing, and every follow-up case a
|   retaliation check-in opens (registered, senior_official), stayed where
|   it was. The independent-queue handler now holds T2-T4 as well;
|   cases.apply_transition already keeps the handler to senior-official
|   cases (Q307).
| - The transfer cap (SLA design §4 rule 3): past the second transfer only
|   the Grievance Office supervisor transfers. The check took any
|   supervisor; it now takes a supervisor whose role is region-wide, or the
|   independent-queue handler for its own cases (Q308).
| - identity.request_unseal checks who asks (a case officer, a supervisor,
|   or the independent-queue handler; staff-console-map.md C12) and spends
|   the identity.unseal step-up the console takes for the request. The
|   audit event names the role.
| - down() puts back cases.apply_transition of 2026_12_10_015500 and
|   identity.request_unseal of 2026_12_10_014800, byte for byte.
*/

return new class extends OwnerMigration
{
    private const HANDLER_ACTIONS = "('start_triage', 'route_case', 'close_early')";

    public function up(): void
    {
        $this->asOwner();

        $this->run([
            "UPDATE cases.transition_rules SET roles = roles || ARRAY['independent_queue_handler'] WHERE action IN ".self::HANDLER_ACTIONS,
            <<<'SQL'
            CREATE OR REPLACE FUNCTION cases.apply_transition(
                p_case_id uuid,
                p_action text,
                p_actor_kind text,
                p_actor_ref uuid,
                p_role text,
                p_reason_code text,
                p_closure_reason text,
                p_office_id uuid,
                p_primary_case_id uuid,
                p_source_ip inet
            ) RETURNS text
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases;
              r cases.transition_rules;
              closure text;
              grant_id uuid;
              primary_state text;
              approver uuid;
              moment timestamptz := clock_timestamp();
            BEGIN
              SELECT * INTO c FROM cases.cases WHERE id = p_case_id FOR UPDATE;

              -- Staff act only on cases they can see: the exclusion set and
              -- the independent queue hold on every transition.
              IF NOT FOUND OR (p_actor_kind = 'staff' AND NOT cases.staff_can_see(c)) THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'no_data_found';
              END IF;

              SELECT * INTO r FROM cases.transition_rules WHERE action = p_action AND from_state = c.state;
              IF NOT FOUND THEN
                RAISE EXCEPTION '% is not allowed from %', p_action, c.state USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              IF r.actor_kind <> p_actor_kind THEN
                RAISE EXCEPTION '% is not a % action', p_action, p_actor_kind USING ERRCODE = 'insufficient_privilege';
              END IF;

              IF p_actor_kind = 'staff' THEN
                IF p_actor_ref IS NULL OR p_actor_ref IS DISTINCT FROM access.current_staff_id() THEN
                  RAISE EXCEPTION 'the actor must be the signed-in staff member' USING ERRCODE = 'insufficient_privilege';
                END IF;
                IF NOT (p_role = ANY (r.roles)) OR NOT EXISTS (
                  SELECT 1 FROM access.role_assignments a
                  WHERE a.staff_user_id = p_actor_ref AND a.role = p_role
                    AND now() <@ tstzrange(a.valid_from, a.valid_to)) THEN
                  RAISE EXCEPTION 'role % may not %', p_role, p_action USING ERRCODE = 'insufficient_privilege';
                END IF;
                -- The independent queue acts only on senior-official cases.
                IF p_role = 'independent_queue_handler' AND c.sensitivity <> 'senior_official' THEN
                  RAISE EXCEPTION 'the independent queue handles senior-official cases only' USING ERRCODE = 'insufficient_privilege';
                END IF;
              ELSIF p_actor_ref IS NOT NULL AND p_actor_kind = 'citizen' THEN
                RAISE EXCEPTION 'citizen events carry no actor reference' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              IF r.needs_reason AND (p_reason_code IS NULL OR p_reason_code !~ '^[a-z][a-z0-9_]*$') THEN
                RAISE EXCEPTION '% needs a reason code', p_action USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF r.needs_office AND p_office_id IS NULL THEN
                RAISE EXCEPTION '% needs an office', p_action USING ERRCODE = 'invalid_parameter_value';
              END IF;

              -- The closure reason: fixed by the rule, or chosen among its list (T4).
              IF r.to_state = 'closed' THEN
                closure := CASE WHEN cardinality(r.closure_reasons) = 1 THEN r.closure_reasons[1] ELSE p_closure_reason END;
                IF closure IS NULL OR NOT (closure = ANY (r.closure_reasons)) THEN
                  RAISE EXCEPTION '% needs one of the closure reasons %', p_action, r.closure_reasons USING ERRCODE = 'invalid_parameter_value';
                END IF;
              END IF;

              IF r.needs_step_up THEN
                grant_id := access.use_step_up('case.' || p_action, p_case_id);
              END IF;

              -- Rules of single transitions.
              CASE r.code
                WHEN 'T6' THEN
                  IF p_office_id IS NOT DISTINCT FROM c.lead_office_id THEN
                    RAISE EXCEPTION 'a transfer needs another office' USING ERRCODE = 'invalid_parameter_value';
                  END IF;
                  -- A transfer for a conflict of interest is never held back by
                  -- the cap, and does not count towards it (SLA §4 rule 4).
                  IF p_reason_code IS DISTINCT FROM 'conflict_of_interest' THEN
                    IF c.transfer_count > cases.transfer_cap(c) THEN
                      RAISE EXCEPTION 'the lead office is fixed after % transfers', cases.transfer_cap(c) + 1
                        USING ERRCODE = 'insufficient_privilege';
                    END IF;
                    -- At the cap only the Grievance Office supervisor transfers
                    -- (SLA §4 rule 3): a supervisor whose role is region-wide.
                    -- The independent queue keeps its senior-official cases.
                    IF c.transfer_count = cases.transfer_cap(c) AND NOT (
                      p_role = 'independent_queue_handler'
                      OR (p_role = 'supervisor' AND EXISTS (
                        SELECT 1 FROM access.role_assignments a
                        WHERE a.staff_user_id = p_actor_ref AND a.role = 'supervisor' AND a.scope_kind = 'region'
                          AND now() <@ tstzrange(a.valid_from, a.valid_to)))) THEN
                      RAISE EXCEPTION 'after % transfers only the Grievance Office supervisor transfers', cases.transfer_cap(c)
                        USING ERRCODE = 'insufficient_privilege';
                    END IF;
                  END IF;
                WHEN 'T14', 'T16' THEN
                  IF r.code = 'T16' AND c.closure_reason NOT IN ('redirected', 'not_accepted') THEN
                    RAISE EXCEPTION 'a % case cannot be appealed', c.closure_reason USING ERRCODE = 'object_not_in_prerequisite_state';
                  END IF;
                  IF c.appeal_count >= 1 THEN
                    RAISE EXCEPTION 'one appeal per case' USING ERRCODE = 'insufficient_privilege';
                  END IF;
                WHEN 'T17', 'T18' THEN
                  -- Outside the original office, and not the one who approved the decision.
                  IF EXISTS (SELECT 1 FROM access.staff_scopes s
                             WHERE s.staff_user_id = p_actor_ref AND s.office_id = c.lead_office_id) THEN
                    RAISE EXCEPTION 'the appellate officer must be outside the lead office' USING ERRCODE = 'insufficient_privilege';
                  END IF;
                  SELECT p.decided_by INTO approver FROM cases.resolution_proposals p
                  WHERE p.case_id = p_case_id AND p.decision = 'approved'
                  ORDER BY p.decided_at DESC LIMIT 1;
                  IF approver = p_actor_ref THEN
                    RAISE EXCEPTION 'the appellate officer must not be the approver' USING ERRCODE = 'insufficient_privilege';
                  END IF;
                WHEN 'T21' THEN
                  SELECT state INTO primary_state FROM cases.cases WHERE id = p_primary_case_id;
                  IF p_primary_case_id IS NULL OR p_primary_case_id = p_case_id OR primary_state IS NULL OR primary_state = 'closed' THEN
                    RAISE EXCEPTION 'a merge needs another open case' USING ERRCODE = 'invalid_parameter_value';
                  END IF;
                WHEN 'T22' THEN
                  IF c.closure_reason = 'withdrawn' THEN
                    RAISE EXCEPTION 'a withdrawn case is never reopened' USING ERRCODE = 'object_not_in_prerequisite_state';
                  END IF;
                ELSE
                  NULL;
              END CASE;

              -- Four-eyes.
              IF r.code = 'T11' THEN
                INSERT INTO cases.resolution_proposals (case_id, outcome_code, proposed_by, proposed_at)
                VALUES (p_case_id, p_reason_code, p_actor_ref, moment);
              ELSIF r.code IN ('T12', 'T13') THEN
                UPDATE cases.resolution_proposals
                SET decision = CASE r.code WHEN 'T12' THEN 'approved' ELSE 'returned' END,
                    decided_by = p_actor_ref, decided_at = moment, step_up_grant_id = grant_id
                WHERE case_id = p_case_id AND decision IS NULL;
                IF NOT FOUND THEN
                  RAISE EXCEPTION 'no proposal to decide' USING ERRCODE = 'object_not_in_prerequisite_state';
                END IF;
              END IF;

              PERFORM set_config('app.in_transition', 'on', true);
              UPDATE cases.cases SET
                state = r.to_state,
                closure_reason = closure,
                closed_at = CASE WHEN r.to_state = 'closed' THEN moment END,
                primary_case_id = CASE WHEN r.code = 'T21' THEN p_primary_case_id END,
                lead_office_id = CASE WHEN r.needs_office THEN p_office_id ELSE lead_office_id END,
                transfer_count = transfer_count + CASE WHEN r.code = 'T6' AND p_reason_code IS DISTINCT FROM 'conflict_of_interest' THEN 1 ELSE 0 END,
                appeal_count = appeal_count + CASE WHEN r.code IN ('T14', 'T16') THEN 1 ELSE 0 END,
                state_changed_at = moment,
                updated_at = moment
              WHERE id = p_case_id;
              PERFORM set_config('app.in_transition', 'off', true);

              PERFORM audit.append(
                p_actor_kind,
                p_actor_ref,
                CASE WHEN p_actor_kind = 'staff' THEN p_role END,
                'case.state_changed',
                p_case_id,
                'cases.cases:' || p_case_id::text,
                jsonb_strip_nulls(jsonb_build_object(
                  'transition', lower(r.code),
                  'action', p_action,
                  'from', c.state,
                  'to', r.to_state,
                  'reason_code', p_reason_code,
                  'closure_reason', closure,
                  'office_id', CASE WHEN r.needs_office THEN p_office_id::text END,
                  'primary_case_id', CASE WHEN r.code = 'T21' THEN p_primary_case_id::text END,
                  'step_up_grant_id', grant_id::text)),
                CASE WHEN p_actor_kind = 'staff' THEN p_source_ip END);

              RETURN r.code;
            END
            $$
            SQL,
            <<<'SQL'
            CREATE OR REPLACE FUNCTION identity.request_unseal(p_case_id uuid, p_reason_code text, p_reason text, p_legal_basis text, p_source_ip inet)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              staff uuid := access.current_staff_id();
              acting text := sla.staff_acts_as(ARRAY['case_officer', 'supervisor', 'independent_queue_handler']);
              c cases.cases;
              request uuid;
            BEGIN
              SELECT * INTO c FROM cases.cases WHERE id = p_case_id;
              IF c.id IS NULL OR staff IS NULL OR NOT cases.staff_can_see(c) THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'no_data_found';
              END IF;
              IF c.identity_mode IS DISTINCT FROM 'confidential' THEN
                RAISE EXCEPTION 'only a confidential filer can be unsealed' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;
              -- Who may ask (C12), and the step-up taken for the request is spent.
              IF acting IS NULL THEN
                RAISE EXCEPTION 'only a case officer, a supervisor or the independent queue asks for an unseal' USING ERRCODE = 'insufficient_privilege';
              END IF;
              PERFORM access.use_step_up('identity.unseal', c.id);

              -- An approval left unused past its window has ended (#546).
              UPDATE identity.unseal_requests
              SET status = 'expired'
              WHERE case_id = c.id AND status = 'approved'
                AND approved_at + identity.unseal_window() < clock_timestamp();

              INSERT INTO identity.unseal_requests (case_id, requested_by, reason_code, reason, legal_basis)
              VALUES (c.id, staff, p_reason_code, p_reason, p_legal_basis)
              RETURNING id INTO request;

              PERFORM audit.append('staff', staff, acting, 'identity.unseal_requested', c.id, 'identity.unseal_requests:' || request::text,
                jsonb_build_object('reason_code', p_reason_code), p_source_ip);

              RETURN request;
            END
            $$
            SQL,
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            "UPDATE cases.transition_rules SET roles = array_remove(roles, 'independent_queue_handler') WHERE action IN ".self::HANDLER_ACTIONS,
            <<<'SQL'
            CREATE OR REPLACE FUNCTION cases.apply_transition(
                p_case_id uuid,
                p_action text,
                p_actor_kind text,
                p_actor_ref uuid,
                p_role text,
                p_reason_code text,
                p_closure_reason text,
                p_office_id uuid,
                p_primary_case_id uuid,
                p_source_ip inet
            ) RETURNS text
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases;
              r cases.transition_rules;
              closure text;
              grant_id uuid;
              primary_state text;
              approver uuid;
              moment timestamptz := clock_timestamp();
            BEGIN
              SELECT * INTO c FROM cases.cases WHERE id = p_case_id FOR UPDATE;

              -- Staff act only on cases they can see: the exclusion set and
              -- the independent queue hold on every transition.
              IF NOT FOUND OR (p_actor_kind = 'staff' AND NOT cases.staff_can_see(c)) THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'no_data_found';
              END IF;

              SELECT * INTO r FROM cases.transition_rules WHERE action = p_action AND from_state = c.state;
              IF NOT FOUND THEN
                RAISE EXCEPTION '% is not allowed from %', p_action, c.state USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              IF r.actor_kind <> p_actor_kind THEN
                RAISE EXCEPTION '% is not a % action', p_action, p_actor_kind USING ERRCODE = 'insufficient_privilege';
              END IF;

              IF p_actor_kind = 'staff' THEN
                IF p_actor_ref IS NULL OR p_actor_ref IS DISTINCT FROM access.current_staff_id() THEN
                  RAISE EXCEPTION 'the actor must be the signed-in staff member' USING ERRCODE = 'insufficient_privilege';
                END IF;
                IF NOT (p_role = ANY (r.roles)) OR NOT EXISTS (
                  SELECT 1 FROM access.role_assignments a
                  WHERE a.staff_user_id = p_actor_ref AND a.role = p_role
                    AND now() <@ tstzrange(a.valid_from, a.valid_to)) THEN
                  RAISE EXCEPTION 'role % may not %', p_role, p_action USING ERRCODE = 'insufficient_privilege';
                END IF;
                -- The independent queue acts only on senior-official cases.
                IF p_role = 'independent_queue_handler' AND c.sensitivity <> 'senior_official' THEN
                  RAISE EXCEPTION 'the independent queue handles senior-official cases only' USING ERRCODE = 'insufficient_privilege';
                END IF;
              ELSIF p_actor_ref IS NOT NULL AND p_actor_kind = 'citizen' THEN
                RAISE EXCEPTION 'citizen events carry no actor reference' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              IF r.needs_reason AND (p_reason_code IS NULL OR p_reason_code !~ '^[a-z][a-z0-9_]*$') THEN
                RAISE EXCEPTION '% needs a reason code', p_action USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF r.needs_office AND p_office_id IS NULL THEN
                RAISE EXCEPTION '% needs an office', p_action USING ERRCODE = 'invalid_parameter_value';
              END IF;

              -- The closure reason: fixed by the rule, or chosen among its list (T4).
              IF r.to_state = 'closed' THEN
                closure := CASE WHEN cardinality(r.closure_reasons) = 1 THEN r.closure_reasons[1] ELSE p_closure_reason END;
                IF closure IS NULL OR NOT (closure = ANY (r.closure_reasons)) THEN
                  RAISE EXCEPTION '% needs one of the closure reasons %', p_action, r.closure_reasons USING ERRCODE = 'invalid_parameter_value';
                END IF;
              END IF;

              IF r.needs_step_up THEN
                grant_id := access.use_step_up('case.' || p_action, p_case_id);
              END IF;

              -- Rules of single transitions.
              CASE r.code
                WHEN 'T6' THEN
                  IF p_office_id IS NOT DISTINCT FROM c.lead_office_id THEN
                    RAISE EXCEPTION 'a transfer needs another office' USING ERRCODE = 'invalid_parameter_value';
                  END IF;
                  -- A transfer for a conflict of interest is never held back by
                  -- the cap, and does not count towards it (SLA §4 rule 4).
                  IF p_reason_code IS DISTINCT FROM 'conflict_of_interest' THEN
                    IF c.transfer_count > cases.transfer_cap(c) THEN
                      RAISE EXCEPTION 'the lead office is fixed after % transfers', cases.transfer_cap(c) + 1
                        USING ERRCODE = 'insufficient_privilege';
                    END IF;
                    IF c.transfer_count = cases.transfer_cap(c) AND p_role <> 'supervisor' THEN
                      RAISE EXCEPTION 'after % transfers only a supervisor transfers', cases.transfer_cap(c)
                        USING ERRCODE = 'insufficient_privilege';
                    END IF;
                  END IF;
                WHEN 'T14', 'T16' THEN
                  IF r.code = 'T16' AND c.closure_reason NOT IN ('redirected', 'not_accepted') THEN
                    RAISE EXCEPTION 'a % case cannot be appealed', c.closure_reason USING ERRCODE = 'object_not_in_prerequisite_state';
                  END IF;
                  IF c.appeal_count >= 1 THEN
                    RAISE EXCEPTION 'one appeal per case' USING ERRCODE = 'insufficient_privilege';
                  END IF;
                WHEN 'T17', 'T18' THEN
                  -- Outside the original office, and not the one who approved the decision.
                  IF EXISTS (SELECT 1 FROM access.staff_scopes s
                             WHERE s.staff_user_id = p_actor_ref AND s.office_id = c.lead_office_id) THEN
                    RAISE EXCEPTION 'the appellate officer must be outside the lead office' USING ERRCODE = 'insufficient_privilege';
                  END IF;
                  SELECT p.decided_by INTO approver FROM cases.resolution_proposals p
                  WHERE p.case_id = p_case_id AND p.decision = 'approved'
                  ORDER BY p.decided_at DESC LIMIT 1;
                  IF approver = p_actor_ref THEN
                    RAISE EXCEPTION 'the appellate officer must not be the approver' USING ERRCODE = 'insufficient_privilege';
                  END IF;
                WHEN 'T21' THEN
                  SELECT state INTO primary_state FROM cases.cases WHERE id = p_primary_case_id;
                  IF p_primary_case_id IS NULL OR p_primary_case_id = p_case_id OR primary_state IS NULL OR primary_state = 'closed' THEN
                    RAISE EXCEPTION 'a merge needs another open case' USING ERRCODE = 'invalid_parameter_value';
                  END IF;
                WHEN 'T22' THEN
                  IF c.closure_reason = 'withdrawn' THEN
                    RAISE EXCEPTION 'a withdrawn case is never reopened' USING ERRCODE = 'object_not_in_prerequisite_state';
                  END IF;
                ELSE
                  NULL;
              END CASE;

              -- Four-eyes.
              IF r.code = 'T11' THEN
                INSERT INTO cases.resolution_proposals (case_id, outcome_code, proposed_by, proposed_at)
                VALUES (p_case_id, p_reason_code, p_actor_ref, moment);
              ELSIF r.code IN ('T12', 'T13') THEN
                UPDATE cases.resolution_proposals
                SET decision = CASE r.code WHEN 'T12' THEN 'approved' ELSE 'returned' END,
                    decided_by = p_actor_ref, decided_at = moment, step_up_grant_id = grant_id
                WHERE case_id = p_case_id AND decision IS NULL;
                IF NOT FOUND THEN
                  RAISE EXCEPTION 'no proposal to decide' USING ERRCODE = 'object_not_in_prerequisite_state';
                END IF;
              END IF;

              PERFORM set_config('app.in_transition', 'on', true);
              UPDATE cases.cases SET
                state = r.to_state,
                closure_reason = closure,
                closed_at = CASE WHEN r.to_state = 'closed' THEN moment END,
                primary_case_id = CASE WHEN r.code = 'T21' THEN p_primary_case_id END,
                lead_office_id = CASE WHEN r.needs_office THEN p_office_id ELSE lead_office_id END,
                transfer_count = transfer_count + CASE WHEN r.code = 'T6' AND p_reason_code IS DISTINCT FROM 'conflict_of_interest' THEN 1 ELSE 0 END,
                appeal_count = appeal_count + CASE WHEN r.code IN ('T14', 'T16') THEN 1 ELSE 0 END,
                state_changed_at = moment,
                updated_at = moment
              WHERE id = p_case_id;
              PERFORM set_config('app.in_transition', 'off', true);

              PERFORM audit.append(
                p_actor_kind,
                p_actor_ref,
                CASE WHEN p_actor_kind = 'staff' THEN p_role END,
                'case.state_changed',
                p_case_id,
                'cases.cases:' || p_case_id::text,
                jsonb_strip_nulls(jsonb_build_object(
                  'transition', lower(r.code),
                  'action', p_action,
                  'from', c.state,
                  'to', r.to_state,
                  'reason_code', p_reason_code,
                  'closure_reason', closure,
                  'office_id', CASE WHEN r.needs_office THEN p_office_id::text END,
                  'primary_case_id', CASE WHEN r.code = 'T21' THEN p_primary_case_id::text END,
                  'step_up_grant_id', grant_id::text)),
                CASE WHEN p_actor_kind = 'staff' THEN p_source_ip END);

              RETURN r.code;
            END
            $$
            SQL,
            <<<'SQL'
            CREATE OR REPLACE FUNCTION identity.request_unseal(p_case_id uuid, p_reason_code text, p_reason text, p_legal_basis text, p_source_ip inet)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              staff uuid := access.current_staff_id();
              c cases.cases;
              request uuid;
            BEGIN
              SELECT * INTO c FROM cases.cases WHERE id = p_case_id;
              IF c.id IS NULL OR staff IS NULL OR NOT cases.staff_can_see(c) THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'no_data_found';
              END IF;
              IF c.identity_mode IS DISTINCT FROM 'confidential' THEN
                RAISE EXCEPTION 'only a confidential filer can be unsealed' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              -- An approval left unused past its window has ended (#546).
              UPDATE identity.unseal_requests
              SET status = 'expired'
              WHERE case_id = c.id AND status = 'approved'
                AND approved_at + identity.unseal_window() < clock_timestamp();

              INSERT INTO identity.unseal_requests (case_id, requested_by, reason_code, reason, legal_basis)
              VALUES (c.id, staff, p_reason_code, p_reason, p_legal_basis)
              RETURNING id INTO request;

              PERFORM audit.append('staff', staff, NULL, 'identity.unseal_requested', c.id, 'identity.unseal_requests:' || request::text,
                jsonb_build_object('reason_code', p_reason_code), p_source_ip);

              RETURN request;
            END
            $$
            SQL,
        ]);
    }
};
