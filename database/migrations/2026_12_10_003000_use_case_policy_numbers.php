<?php

use App\Database\OwnerMigration;

/*
| The case's own policy numbers (issue #131; A28, Q36; sla-escalation.md
| §1, §2.4). Module M4, Lane 2.
|
| The transfer cap, the rating window and the appeal window were constants
| (cases.transfer_cap(), cases.rating_window(), cases.appeal_window()).
| They now come from the SLA policy version the case got when it was
| registered, so a policy change never alters a case already filed, and an
| urgent case gets its own appeal window (10 days in the seeded policy).
| The constants stay as the fallback for a case with no version.
|
| cases.apply_transition, citizen.rate, citizen.lodge_appeal and
| sla.wanted_escalation are replaced with the one change of calling the
| case's numbers; down() puts the earlier bodies back.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            // The case's own numbers, from the policy version it got when it
            // was registered (#123); the old constants are the fallback.
            <<<'SQL'
            CREATE FUNCTION cases.transfer_cap(p_case cases.cases) RETURNS smallint
            LANGUAGE sql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT coalesce(
                (SELECT v.transfer_cap FROM sla.sla_policy_versions v WHERE v.id = p_case.sla_policy_version_id),
                cases.transfer_cap())
            $$
            SQL,
            <<<'SQL'
            CREATE FUNCTION cases.rating_window(p_case cases.cases) RETURNS interval
            LANGUAGE sql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT coalesce(
                (SELECT make_interval(days => v.rating_window_days) FROM sla.sla_policy_versions v WHERE v.id = p_case.sla_policy_version_id),
                cases.rating_window())
            $$
            SQL,
            <<<'SQL'
            CREATE FUNCTION cases.appeal_window(p_case cases.cases) RETURNS interval
            LANGUAGE sql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT coalesce(
                (SELECT make_interval(days => v.appeal_days) FROM sla.sla_policy_versions v WHERE v.id = p_case.sla_policy_version_id),
                cases.appeal_window())
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.transfer_cap(cases.cases) FROM PUBLIC',
            'REVOKE EXECUTE ON FUNCTION cases.rating_window(cases.cases) FROM PUBLIC',
            'REVOKE EXECUTE ON FUNCTION cases.appeal_window(cases.cases) FROM PUBLIC',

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
                  IF c.transfer_count > cases.transfer_cap(c) THEN
                    RAISE EXCEPTION 'the lead office is fixed after % transfers', cases.transfer_cap(c) + 1
                      USING ERRCODE = 'insufficient_privilege';
                  END IF;
                  IF c.transfer_count = cases.transfer_cap(c) AND p_role <> 'supervisor' THEN
                    RAISE EXCEPTION 'after % transfers only a supervisor transfers', cases.transfer_cap(c)
                      USING ERRCODE = 'insufficient_privilege';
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
                transfer_count = transfer_count + CASE WHEN r.code = 'T6' THEN 1 ELSE 0 END,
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
            CREATE OR REPLACE FUNCTION citizen.rate(p_case_id uuid, p_proof text, p_score smallint, p_comment text, p_comment_language text)
            RETURNS boolean
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases;
            BEGIN
              PERFORM citizen.require_proof(p_case_id, p_proof);
              SELECT * INTO c FROM cases.cases WHERE id = p_case_id FOR UPDATE;

              IF c.state <> 'resolved' THEN
                RAISE EXCEPTION 'only a decided case can be rated' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;
              IF clock_timestamp() > c.state_changed_at + cases.rating_window(c) THEN
                RAISE EXCEPTION 'the rating window has ended' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              INSERT INTO cases.ratings (case_id, score, comment, comment_language)
              VALUES (p_case_id, p_score, nullif(p_comment, ''), CASE WHEN nullif(p_comment, '') IS NOT NULL THEN p_comment_language END);

              PERFORM audit.append('citizen', NULL, NULL, 'case.rated', p_case_id, 'cases.ratings:' || p_case_id::text,
                jsonb_build_object('score', p_score), NULL);

              IF p_score > cases.poor_score() THEN
                PERFORM cases.apply_transition(p_case_id, 'close_after_rating', 'system', NULL, NULL, NULL, NULL, NULL, NULL, NULL);
                RETURN false;
              END IF;

              RETURN true;
            END
            $$
            SQL,

            <<<'SQL'
            CREATE OR REPLACE FUNCTION citizen.lodge_appeal(p_case_id uuid, p_proof text, p_grounds_code text, p_grounds text, p_grounds_language text)
            RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases;
              score smallint;
            BEGIN
              PERFORM citizen.require_proof(p_case_id, p_proof);
              SELECT * INTO c FROM cases.cases WHERE id = p_case_id FOR UPDATE;

              IF c.state = 'resolved' THEN
                SELECT r.score INTO score FROM cases.ratings r WHERE r.case_id = p_case_id;
                IF score IS NULL OR score > cases.poor_score() THEN
                  RAISE EXCEPTION 'an appeal after a decision needs a Poor rating first' USING ERRCODE = 'object_not_in_prerequisite_state';
                END IF;
                IF clock_timestamp() > c.state_changed_at + cases.rating_window(c) THEN
                  RAISE EXCEPTION 'the rating window has ended' USING ERRCODE = 'object_not_in_prerequisite_state';
                END IF;
              ELSIF c.state = 'closed' AND clock_timestamp() > c.closed_at + cases.appeal_window(c) THEN
                RAISE EXCEPTION 'the appeal window has ended' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              -- The transition checks the state, the closure reason and one appeal.
              PERFORM cases.apply_transition(p_case_id, 'lodge_appeal', 'citizen', NULL, NULL, NULL, NULL, NULL, NULL, NULL);

              INSERT INTO cases.appeals (case_id, grounds_code, grounds, grounds_language)
              VALUES (p_case_id, p_grounds_code, nullif(p_grounds, ''),
                CASE WHEN nullif(p_grounds, '') IS NOT NULL THEN p_grounds_language END);
            END
            $$
            SQL,

            <<<'SQL'
            CREATE OR REPLACE FUNCTION sla.wanted_escalation(
                p_case cases.cases, p_at timestamptz,
                OUT level smallint, OUT trigger text, OUT reason text, OUT clock_id uuid, OUT in_breach boolean)
            LANGUAGE plpgsql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              r sla.case_clocks;
              f sla.case_clocks;
              r_due timestamptz;
              r_breach boolean;
              f_breach boolean;
              pct numeric;
            BEGIN
              in_breach := false;
              SELECT * INTO r FROM sla.case_clocks k
                WHERE k.case_id = p_case.id AND k.kind = 'resolution' AND k.stopped_at IS NULL;
              IF NOT FOUND THEN
                RETURN;
              END IF;
              SELECT * INTO f FROM sla.case_clocks k
                WHERE k.case_id = p_case.id AND k.kind = 'first_response' AND k.stopped_at IS NULL;

              r_due := sla.clock_due_at(r, p_at);
              r_breach := p_at > r_due;
              f_breach := false;
              IF f.id IS NOT NULL THEN
                f_breach := p_at > sla.clock_due_at(f, p_at);
              END IF;
              in_breach := r_breach OR f_breach;
              clock_id := r.id;

              IF r_breach AND NOT EXISTS (SELECT 1 FROM sla.interim_replies i WHERE i.clock_id = r.id AND i.sent_at <= p_at) THEN
                level := 3; trigger := 'breach'; reason := 'breach_without_reply';
              ELSIF r_breach AND p_at - r_due > interval '7 days' THEN
                level := 3; trigger := 'breach'; reason := 'breach_over_7_days';
              ELSIF p_case.is_urgent AND in_breach THEN
                level := 3; trigger := 'breach'; reason := 'urgent_breach';
                clock_id := CASE WHEN r_breach THEN r.id ELSE f.id END;
              ELSIF p_case.transfer_count >= cases.transfer_cap(p_case) THEN
                level := 3; trigger := 'transfer_cap'; reason := 'transfer_cap';
              ELSIF r_breach THEN
                level := 2; trigger := 'breach'; reason := 'breach_with_reply';
              ELSIF f_breach THEN
                level := 1; trigger := 'breach'; reason := 'first_response_breach'; clock_id := f.id;
              ELSE
                pct := sla.clock_used_pct(r, p_at);
                IF pct >= (SELECT v.at_risk_pct FROM sla.sla_policy_versions v WHERE v.id = r.policy_version_id) THEN
                  level := 1; trigger := 'threshold'; reason := 'at_risk';
                ELSIF pct >= 50 THEN
                  level := 0; trigger := 'threshold'; reason := 'half_time';
                ELSE
                  clock_id := NULL;
                END IF;
              END IF;
            END
            $$
            SQL,
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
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
                  IF c.transfer_count > cases.transfer_cap() THEN
                    RAISE EXCEPTION 'the lead office is fixed after % transfers', cases.transfer_cap() + 1
                      USING ERRCODE = 'insufficient_privilege';
                  END IF;
                  IF c.transfer_count = cases.transfer_cap() AND p_role <> 'supervisor' THEN
                    RAISE EXCEPTION 'after % transfers only a supervisor transfers', cases.transfer_cap()
                      USING ERRCODE = 'insufficient_privilege';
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
                transfer_count = transfer_count + CASE WHEN r.code = 'T6' THEN 1 ELSE 0 END,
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
            CREATE OR REPLACE FUNCTION citizen.rate(p_case_id uuid, p_proof text, p_score smallint, p_comment text, p_comment_language text)
            RETURNS boolean
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases;
            BEGIN
              PERFORM citizen.require_proof(p_case_id, p_proof);
              SELECT * INTO c FROM cases.cases WHERE id = p_case_id FOR UPDATE;

              IF c.state <> 'resolved' THEN
                RAISE EXCEPTION 'only a decided case can be rated' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;
              IF clock_timestamp() > c.state_changed_at + cases.rating_window() THEN
                RAISE EXCEPTION 'the rating window has ended' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              INSERT INTO cases.ratings (case_id, score, comment, comment_language)
              VALUES (p_case_id, p_score, nullif(p_comment, ''), CASE WHEN nullif(p_comment, '') IS NOT NULL THEN p_comment_language END);

              PERFORM audit.append('citizen', NULL, NULL, 'case.rated', p_case_id, 'cases.ratings:' || p_case_id::text,
                jsonb_build_object('score', p_score), NULL);

              IF p_score > cases.poor_score() THEN
                PERFORM cases.apply_transition(p_case_id, 'close_after_rating', 'system', NULL, NULL, NULL, NULL, NULL, NULL, NULL);
                RETURN false;
              END IF;

              RETURN true;
            END
            $$
            SQL,

            <<<'SQL'
            CREATE OR REPLACE FUNCTION citizen.lodge_appeal(p_case_id uuid, p_proof text, p_grounds_code text, p_grounds text, p_grounds_language text)
            RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases;
              score smallint;
            BEGIN
              PERFORM citizen.require_proof(p_case_id, p_proof);
              SELECT * INTO c FROM cases.cases WHERE id = p_case_id FOR UPDATE;

              IF c.state = 'resolved' THEN
                SELECT r.score INTO score FROM cases.ratings r WHERE r.case_id = p_case_id;
                IF score IS NULL OR score > cases.poor_score() THEN
                  RAISE EXCEPTION 'an appeal after a decision needs a Poor rating first' USING ERRCODE = 'object_not_in_prerequisite_state';
                END IF;
                IF clock_timestamp() > c.state_changed_at + cases.rating_window() THEN
                  RAISE EXCEPTION 'the rating window has ended' USING ERRCODE = 'object_not_in_prerequisite_state';
                END IF;
              ELSIF c.state = 'closed' AND clock_timestamp() > c.closed_at + cases.appeal_window() THEN
                RAISE EXCEPTION 'the appeal window has ended' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              -- The transition checks the state, the closure reason and one appeal.
              PERFORM cases.apply_transition(p_case_id, 'lodge_appeal', 'citizen', NULL, NULL, NULL, NULL, NULL, NULL, NULL);

              INSERT INTO cases.appeals (case_id, grounds_code, grounds, grounds_language)
              VALUES (p_case_id, p_grounds_code, nullif(p_grounds, ''),
                CASE WHEN nullif(p_grounds, '') IS NOT NULL THEN p_grounds_language END);
            END
            $$
            SQL,

            <<<'SQL'
            CREATE OR REPLACE FUNCTION sla.wanted_escalation(
                p_case cases.cases, p_at timestamptz,
                OUT level smallint, OUT trigger text, OUT reason text, OUT clock_id uuid, OUT in_breach boolean)
            LANGUAGE plpgsql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              r sla.case_clocks;
              f sla.case_clocks;
              r_due timestamptz;
              r_breach boolean;
              f_breach boolean;
              pct numeric;
            BEGIN
              in_breach := false;
              SELECT * INTO r FROM sla.case_clocks k
                WHERE k.case_id = p_case.id AND k.kind = 'resolution' AND k.stopped_at IS NULL;
              IF NOT FOUND THEN
                RETURN;
              END IF;
              SELECT * INTO f FROM sla.case_clocks k
                WHERE k.case_id = p_case.id AND k.kind = 'first_response' AND k.stopped_at IS NULL;

              r_due := sla.clock_due_at(r, p_at);
              r_breach := p_at > r_due;
              f_breach := false;
              IF f.id IS NOT NULL THEN
                f_breach := p_at > sla.clock_due_at(f, p_at);
              END IF;
              in_breach := r_breach OR f_breach;
              clock_id := r.id;

              IF r_breach AND NOT EXISTS (SELECT 1 FROM sla.interim_replies i WHERE i.clock_id = r.id AND i.sent_at <= p_at) THEN
                level := 3; trigger := 'breach'; reason := 'breach_without_reply';
              ELSIF r_breach AND p_at - r_due > interval '7 days' THEN
                level := 3; trigger := 'breach'; reason := 'breach_over_7_days';
              ELSIF p_case.is_urgent AND in_breach THEN
                level := 3; trigger := 'breach'; reason := 'urgent_breach';
                clock_id := CASE WHEN r_breach THEN r.id ELSE f.id END;
              ELSIF p_case.transfer_count >= cases.transfer_cap() THEN
                level := 3; trigger := 'transfer_cap'; reason := 'transfer_cap';
              ELSIF r_breach THEN
                level := 2; trigger := 'breach'; reason := 'breach_with_reply';
              ELSIF f_breach THEN
                level := 1; trigger := 'breach'; reason := 'first_response_breach'; clock_id := f.id;
              ELSE
                pct := sla.clock_used_pct(r, p_at);
                IF pct >= (SELECT v.at_risk_pct FROM sla.sla_policy_versions v WHERE v.id = r.policy_version_id) THEN
                  level := 1; trigger := 'threshold'; reason := 'at_risk';
                ELSIF pct >= 50 THEN
                  level := 0; trigger := 'threshold'; reason := 'half_time';
                ELSE
                  clock_id := NULL;
                END IF;
              END IF;
            END
            $$
            SQL,
            'DROP FUNCTION cases.appeal_window(cases.cases)',
            'DROP FUNCTION cases.rating_window(cases.cases)',
            'DROP FUNCTION cases.transfer_cap(cases.cases)',
        ]);
    }
};
