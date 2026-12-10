<?php

use App\Database\OwnerMigration;

/*
| The case state machine (domain-model.md §1; data-model.md §6; issue #62).
|
| - cases.cases gets its state and the attributes that transitions change.
|   A trigger refuses any change to them that does not come from
|   cases.apply_transition(), and a new case must start as 'registered' (T1).
| - cases.transition_rules holds T2–T22 as rows: from which state, by which
|   action, to which state, by whom, and what each needs.
| - cases.apply_transition() is the one place a state changes. It locks the
|   case, checks the rule and the actor, changes the row and writes exactly
|   one case.state_changed audit event, all in the caller's transaction.
|   Nobody may call it directly. Staff reach it through
|   cases.staff_transition(); the worker through cases.system_transition().
|   Citizens will reach it through the citizen functions (intake, Lane 1).
| - Checked here, because a column can express them (domain-model §1.8;
|   data-model §6): the case is visible to the actor (so the exclusion set
|   holds on every transition), the actor holds the role now, four-eyes on
|   T12, step-up on T12 and T22, one appeal, the transfer cap (A28), and the
|   appellate officer rule (outside the lead office, not the approver).
| - Not here yet:
|   - the clocks (SLA module, #17, Lane 2)
|   - the outbox (messaging, Lane 2)
|   - the time periods (rating, appeal, no-reply, reopen), which a declared
|     shutdown can extend: the application layer checks them, against
|     state_changed_at
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            ALTER TABLE cases.cases
                ADD COLUMN state text NOT NULL DEFAULT 'registered'
                    CONSTRAINT cases_state_known CHECK (state IN (
                        'registered', 'triage', 'assigned', 'investigation', 'awaiting_citizen',
                        'on_hold', 'pending_approval', 'resolved', 'appeal', 'closed')),
                ADD COLUMN closure_reason text
                    CONSTRAINT cases_closure_reason_known CHECK (closure_reason IN (
                        'resolved', 'appeal_dismissed', 'redirected', 'not_accepted',
                        'withdrawn', 'no_response', 'merged')),
                ADD COLUMN state_changed_at timestamptz NOT NULL DEFAULT now(),
                ADD COLUMN closed_at timestamptz,
                ADD COLUMN primary_case_id uuid REFERENCES cases.cases (id),
                ADD COLUMN transfer_count smallint NOT NULL DEFAULT 0
                    CONSTRAINT cases_transfer_count_not_negative CHECK (transfer_count >= 0),
                ADD COLUMN appeal_count smallint NOT NULL DEFAULT 0
                    CONSTRAINT cases_one_appeal CHECK (appeal_count BETWEEN 0 AND 1),
                ADD CONSTRAINT cases_closure_reason_only_when_closed
                    CHECK ((state = 'closed') = (closure_reason IS NOT NULL)),
                ADD CONSTRAINT cases_closed_at_only_when_closed
                    CHECK ((state = 'closed') = (closed_at IS NOT NULL)),
                ADD CONSTRAINT cases_primary_only_when_merged
                    CHECK (coalesce(closure_reason = 'merged', false) = (primary_case_id IS NOT NULL)),
                ADD CONSTRAINT cases_not_merged_into_itself
                    CHECK (primary_case_id <> id)
            SQL,
            "COMMENT ON COLUMN cases.cases.state IS 'Changed only by cases.apply_transition (data-model.md §6).'",
            "COMMENT ON COLUMN cases.cases.state_changed_at IS 'When the case entered its state. The application checks the rating, appeal, no-reply and reopen periods against it.'",
            'CREATE INDEX cases_state_idx ON cases.cases (state)',

            <<<'SQL'
            CREATE TABLE cases.transition_rules (
                code text NOT NULL CHECK (code ~ '^T([2-9]|1[0-9]|2[0-2])$'),
                action text NOT NULL CHECK (action ~ '^[a-z][a-z_]*$'),
                from_state text NOT NULL,
                to_state text NOT NULL,
                actor_kind text NOT NULL CHECK (actor_kind IN ('staff', 'citizen', 'system')),
                roles text[] NOT NULL DEFAULT '{}',
                closure_reasons text[] NOT NULL DEFAULT '{}',
                needs_reason boolean NOT NULL DEFAULT false,
                needs_office boolean NOT NULL DEFAULT false,
                needs_step_up boolean NOT NULL DEFAULT false,
                PRIMARY KEY (action, from_state),
                CHECK ((actor_kind = 'staff') = (cardinality(roles) > 0)),
                CHECK ((to_state = 'closed') = (cardinality(closure_reasons) > 0))
            )
            SQL,
            "COMMENT ON TABLE cases.transition_rules IS 'T2–T22 of domain-model.md §1.3, one row per action and starting state. T1 is the INSERT of a registered case.'",

            // 'open' below expands to every state except closed.
            <<<'SQL'
            INSERT INTO cases.transition_rules
                (code, action, from_state, to_state, actor_kind, roles, closure_reasons, needs_reason, needs_office, needs_step_up)
            SELECT r.code, r.action, f.from_state, r.to_state, r.actor_kind, r.roles::text[], r.closure_reasons::text[], r.needs_reason, r.needs_office, r.needs_step_up
            FROM (VALUES
                ('T2',  'start_triage',        '{registered}',                    'triage',           'staff',   '{triage_officer}',                                                   '{}',                              false, false, false),
                ('T3',  'route_case',          '{triage}',                        'assigned',         'staff',   '{triage_officer}',                                                   '{}',                              false, true,  false),
                ('T4',  'close_early',         '{registered,triage}',             'closed',           'staff',   '{triage_officer}',                                                   '{redirected,not_accepted}',       true,  false, false),
                ('T5',  'accept_case',         '{assigned}',                      'investigation',    'staff',   '{case_officer,independent_queue_handler}',                           '{}',                              false, false, false),
                ('T6',  'transfer_case',       '{assigned,investigation}',        'assigned',         'staff',   '{case_officer,supervisor,independent_queue_handler}',                '{}',                              true,  true,  false),
                ('T7',  'request_information', '{investigation}',                 'awaiting_citizen', 'staff',   '{case_officer,independent_queue_handler}',                           '{}',                              false, false, false),
                ('T8',  'provide_information', '{awaiting_citizen}',              'investigation',    'citizen', '{}',                                                                 '{}',                              false, false, false),
                ('T8',  'cancel_request',      '{awaiting_citizen}',              'investigation',    'staff',   '{case_officer,independent_queue_handler}',                           '{}',                              false, false, false),
                ('T9',  'put_on_hold',         '{investigation}',                 'on_hold',          'staff',   '{supervisor,independent_queue_handler}',                             '{}',                              true,  false, false),
                ('T10', 'resume_case',         '{on_hold}',                       'investigation',    'staff',   '{case_officer,supervisor,independent_queue_handler}',                '{}',                              false, false, false),
                ('T11', 'propose_resolution',  '{investigation}',                 'pending_approval', 'staff',   '{case_officer,independent_queue_handler}',                           '{}',                              true,  false, false),
                ('T12', 'approve_resolution',  '{pending_approval}',              'resolved',         'staff',   '{supervisor,independent_queue_handler}',                             '{}',                              false, false, true),
                ('T13', 'return_proposal',     '{pending_approval}',              'investigation',    'staff',   '{supervisor,independent_queue_handler}',                             '{}',                              true,  false, false),
                ('T14', 'lodge_appeal',        '{resolved}',                      'appeal',           'citizen', '{}',                                                                 '{}',                              false, false, false),
                ('T15', 'close_after_rating',  '{resolved}',                      'closed',           'system',  '{}',                                                                 '{resolved}',                      false, false, false),
                ('T16', 'lodge_appeal',        '{closed}',                        'appeal',           'citizen', '{}',                                                                 '{}',                              false, false, false),
                ('T17', 'uphold_appeal',       '{appeal}',                        'assigned',         'staff',   '{appellate_officer}',                                                '{}',                              true,  true,  false),
                ('T18', 'dismiss_appeal',      '{appeal}',                        'closed',           'staff',   '{appellate_officer}',                                                '{appeal_dismissed}',              true,  false, false),
                ('T19', 'withdraw_case',       '{open}',                          'closed',           'citizen', '{}',                                                                 '{withdrawn}',                     false, false, false),
                ('T20', 'close_no_response',   '{awaiting_citizen}',              'closed',           'staff',   '{supervisor,independent_queue_handler}',                             '{no_response}',                   false, false, false),
                ('T21', 'merge_case',          '{open}',                          'closed',           'staff',   '{supervisor,independent_queue_handler}',                             '{merged}',                        false, false, false),
                ('T22', 'reopen_case',         '{closed}',                        'investigation',    'staff',   '{supervisor,independent_queue_handler}',                             '{}',                              true,  false, true)
            ) AS r (code, action, from_states, to_state, actor_kind, roles, closure_reasons, needs_reason, needs_office, needs_step_up)
            CROSS JOIN LATERAL unnest(
                CASE WHEN r.from_states::text[] = '{open}'::text[]
                     THEN '{registered,triage,assigned,investigation,awaiting_citizen,on_hold,pending_approval,resolved,appeal}'::text[]
                     ELSE r.from_states::text[] END
            ) AS f (from_state)
            SQL,
            // Read by the staff console to offer only the actions that apply.
            // Reference data, the same for everyone; RLS is on as for every
            // table in cases (RolesTest).
            'ALTER TABLE cases.transition_rules ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE cases.transition_rules FORCE ROW LEVEL SECURITY',
            'CREATE POLICY everyone_reads ON cases.transition_rules FOR SELECT TO gms_staff, gms_worker USING (true)',
            'GRANT SELECT ON cases.transition_rules TO gms_staff, gms_worker',

            // Four-eyes (T11–T13). The text the citizen reads (explanation,
            // corrective action) comes with the resolution screen.
            <<<'SQL'
            CREATE TABLE cases.resolution_proposals (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                case_id uuid NOT NULL REFERENCES cases.cases (id),
                outcome_code text NOT NULL CHECK (outcome_code ~ '^[a-z][a-z0-9_]*$'),
                proposed_by uuid NOT NULL REFERENCES access.staff_users (id),
                proposed_at timestamptz NOT NULL DEFAULT now(),
                decision text CHECK (decision IN ('approved', 'returned')),
                decided_by uuid REFERENCES access.staff_users (id),
                decided_at timestamptz,
                step_up_grant_id uuid REFERENCES access.step_up_grants (id),
                CONSTRAINT resolution_proposals_four_eyes CHECK (decided_by <> proposed_by),
                CONSTRAINT resolution_proposals_decided_together
                    CHECK ((decision IS NULL) = (decided_by IS NULL) AND (decision IS NULL) = (decided_at IS NULL)),
                CONSTRAINT resolution_proposals_approval_needs_step_up
                    CHECK ((decision = 'approved') = (step_up_grant_id IS NOT NULL))
            )
            SQL,
            'CREATE UNIQUE INDEX resolution_proposals_one_open ON cases.resolution_proposals (case_id) WHERE decision IS NULL',
            'ALTER TABLE cases.resolution_proposals ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE cases.resolution_proposals FORCE ROW LEVEL SECURITY',
            <<<'SQL'
            CREATE POLICY staff_read ON cases.resolution_proposals FOR SELECT TO gms_staff
                USING (EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = resolution_proposals.case_id))
            SQL,
            'GRANT SELECT ON cases.resolution_proposals TO gms_staff',

            // The guard. A custom setting is not a secret: anyone who may
            // UPDATE cases.cases could set it. Today only gms_owner may, and
            // gms_owner's functions are the ones that set it.
            <<<'SQL'
            CREATE FUNCTION cases.guard_state() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF coalesce(current_setting('app.in_transition', true), '') = 'on' THEN
                RETURN NEW;
              END IF;

              IF TG_OP = 'INSERT' THEN
                IF NEW.state <> 'registered' OR NEW.closure_reason IS NOT NULL OR NEW.closed_at IS NOT NULL
                   OR NEW.primary_case_id IS NOT NULL OR NEW.transfer_count <> 0 OR NEW.appeal_count <> 0 THEN
                  RAISE EXCEPTION 'a new case starts as registered (T1)' USING ERRCODE = 'insufficient_privilege';
                END IF;
                NEW.state_changed_at := now();
                RETURN NEW;
              END IF;

              IF (NEW.state, NEW.closure_reason, NEW.state_changed_at, NEW.closed_at, NEW.primary_case_id,
                  NEW.transfer_count, NEW.appeal_count, NEW.lead_office_id)
                 IS DISTINCT FROM
                 (OLD.state, OLD.closure_reason, OLD.state_changed_at, OLD.closed_at, OLD.primary_case_id,
                  OLD.transfer_count, OLD.appeal_count, OLD.lead_office_id) THEN
                RAISE EXCEPTION 'the state of a case changes only through cases.apply_transition'
                  USING ERRCODE = 'insufficient_privilege';
              END IF;

              RETURN NEW;
            END
            $$
            SQL,
            'CREATE TRIGGER guard_state BEFORE INSERT OR UPDATE ON cases.cases FOR EACH ROW EXECUTE FUNCTION cases.guard_state()',

            'CREATE FUNCTION cases.transfer_cap() RETURNS smallint LANGUAGE sql IMMUTABLE AS $$ SELECT 2::smallint $$',
            "COMMENT ON FUNCTION cases.transfer_cap() IS 'A28 (sla-escalation.md §1): after this many transfers only a supervisor transfers, once, to a fixed lead office.'",

            <<<'SQL'
            CREATE FUNCTION cases.apply_transition(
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
            "COMMENT ON FUNCTION cases.apply_transition(uuid, text, text, uuid, text, text, text, uuid, uuid, inet) IS 'The one place a case changes state (data-model.md §6). Granted to nobody: called by cases.staff_transition, cases.system_transition and the citizen functions.'",

            <<<'SQL'
            CREATE FUNCTION cases.staff_transition(
                p_case_id uuid,
                p_action text,
                p_role text,
                p_reason_code text DEFAULT NULL,
                p_closure_reason text DEFAULT NULL,
                p_office_id uuid DEFAULT NULL,
                p_primary_case_id uuid DEFAULT NULL,
                p_source_ip inet DEFAULT NULL
            ) RETURNS text
            LANGUAGE sql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT cases.apply_transition(p_case_id, p_action, 'staff', access.current_staff_id(), p_role,
                p_reason_code, p_closure_reason, p_office_id, p_primary_case_id, p_source_ip)
            $$
            SQL,
            'GRANT EXECUTE ON FUNCTION cases.staff_transition(uuid, text, text, text, text, uuid, uuid, inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION cases.system_transition(p_case_id uuid, p_action text) RETURNS text
            LANGUAGE sql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT cases.apply_transition(p_case_id, p_action, 'system', NULL, NULL, NULL, NULL, NULL, NULL, NULL)
            $$
            SQL,
            'GRANT EXECUTE ON FUNCTION cases.system_transition(uuid, text) TO gms_worker',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION cases.system_transition(uuid, text)',
            'DROP FUNCTION cases.staff_transition(uuid, text, text, text, text, uuid, uuid, inet)',
            'DROP FUNCTION cases.apply_transition(uuid, text, text, uuid, text, text, text, uuid, uuid, inet)',
            'DROP FUNCTION cases.transfer_cap()',
            'DROP TRIGGER guard_state ON cases.cases',
            'DROP FUNCTION cases.guard_state()',
            'DROP TABLE cases.resolution_proposals',
            'DROP TABLE cases.transition_rules',
            <<<'SQL'
            ALTER TABLE cases.cases
                DROP COLUMN appeal_count,
                DROP COLUMN transfer_count,
                DROP COLUMN primary_case_id,
                DROP COLUMN closed_at,
                DROP COLUMN state_changed_at,
                DROP COLUMN closure_reason,
                DROP COLUMN state
            SQL,
        ]);
    }
};
