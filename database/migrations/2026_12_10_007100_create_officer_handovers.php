<?php

use App\Database\OwnerMigration;

/*
| Handing a case to another officer of the same office (issue #232;
| data-model.md §3.1 assignments; domain-model.md T5, T6; Q57; Q77;
| Q84). Module M3, Lane 1.
|
| - cases.officer_handovers: which accepted assignment a supervisor
|   handed over, to which new one, why and when. Never deleted or
|   changed; the reason is cleared when the case is tombstoned.
| - cases.hand_over_case(case, officer, reason, ip), for gms_staff: a
|   supervisor, or the independent queue, who sees the case, ends its
|   open assignment and opens one for the new officer in the same office,
|   accepted at once. The state, the lead office and the clocks do not
|   change. It needs an officer to replace (from T5 on, closed included,
|   so a reopened case goes to the new officer, Q57). The new officer is
|   active, may accept cases (case_officer or independent_queue_handler)
|   and sees the case under the same rules as everyone
|   (cases.staff_can_see: exclusions, the independent queue, scope).
| - Audited on the case as case.officer_handed_over, without the reason.
| - Staff read, through RLS, the handovers of the cases they see.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE cases.officer_handovers (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                case_id uuid NOT NULL REFERENCES cases.cases (id),
                from_assignment_id uuid NOT NULL UNIQUE REFERENCES cases.assignments (id),
                to_assignment_id uuid NOT NULL UNIQUE REFERENCES cases.assignments (id),
                reason text CHECK (char_length(btrim(reason, E' \t\r\n')) BETWEEN 1 AND 1000),
                handed_by uuid NOT NULL REFERENCES access.staff_users (id),
                handed_role text NOT NULL,
                handed_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                CONSTRAINT officer_handovers_two_assignments CHECK (from_assignment_id <> to_assignment_id)
            )
            SQL,
            "COMMENT ON TABLE cases.officer_handovers IS 'Each handover of a case to another officer of the same office (Q84). Never deleted or changed; the reason is cleared when the case is tombstoned.'",
            'CREATE INDEX officer_handovers_case_idx ON cases.officer_handovers (case_id)',

            <<<'SQL'
            CREATE FUNCTION cases.guard_officer_handover() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'handovers are never deleted' USING ERRCODE = '55000';
              END IF;
              IF (NEW.id, NEW.case_id, NEW.from_assignment_id, NEW.to_assignment_id, NEW.handed_by, NEW.handed_role, NEW.handed_at)
                   IS DISTINCT FROM (OLD.id, OLD.case_id, OLD.from_assignment_id, OLD.to_assignment_id, OLD.handed_by, OLD.handed_role, OLD.handed_at)
                 OR (NEW.reason IS NOT NULL AND NEW.reason IS DISTINCT FROM OLD.reason) THEN
                RAISE EXCEPTION 'handovers are never changed' USING ERRCODE = '55000';
              END IF;
              IF NEW.reason IS NULL AND OLD.reason IS NOT NULL
                 AND NOT EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = NEW.case_id AND c.tombstoned_at IS NOT NULL) THEN
                RAISE EXCEPTION 'a reason goes only at the tombstone' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            'CREATE TRIGGER guard_officer_handover BEFORE UPDATE OR DELETE ON cases.officer_handovers FOR EACH ROW EXECUTE FUNCTION cases.guard_officer_handover()',

            <<<'SQL'
            CREATE FUNCTION cases.officer_handovers_tombstoned() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              UPDATE cases.officer_handovers SET reason = NULL WHERE case_id = NEW.id AND reason IS NOT NULL;
              RETURN NULL;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.officer_handovers_tombstoned() FROM PUBLIC',
            <<<'SQL'
            CREATE TRIGGER officer_handovers_tombstone AFTER UPDATE OF tombstoned_at ON cases.cases FOR EACH ROW
            WHEN (OLD.tombstoned_at IS NULL AND NEW.tombstoned_at IS NOT NULL)
            EXECUTE FUNCTION cases.officer_handovers_tombstoned()
            SQL,

            <<<'SQL'
            CREATE FUNCTION cases.hand_over_case(p_case_id uuid, p_officer_id uuid, p_reason text, p_source_ip inet) RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases;
              a cases.assignments;
              staff uuid := access.current_staff_id();
              actor_role text;
              officer_sees boolean;
              moment timestamptz := clock_timestamp();
              new_assignment uuid;
              handover uuid;
            BEGIN
              SELECT * INTO c FROM cases.cases WHERE id = p_case_id FOR UPDATE;
              IF c.id IS NULL OR staff IS NULL OR NOT cases.staff_can_see(c) OR c.tombstoned_at IS NOT NULL THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'no_data_found';
              END IF;
              actor_role := sla.staff_acts_as(ARRAY['supervisor', 'independent_queue_handler']);
              IF actor_role IS NULL THEN
                RAISE EXCEPTION 'only a supervisor hands a case to another officer' USING ERRCODE = 'insufficient_privilege';
              END IF;

              SELECT * INTO a FROM cases.assignments WHERE case_id = c.id AND ended_at IS NULL FOR UPDATE;
              IF a.id IS NULL OR a.officer_id IS NULL THEN
                RAISE EXCEPTION 'no officer has accepted this case yet' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              IF p_officer_id IS NULL OR NOT EXISTS (
                   SELECT 1 FROM access.staff_users u JOIN access.role_assignments r ON r.staff_user_id = u.id
                   WHERE u.id = p_officer_id AND u.status = 'active'
                     AND r.role IN ('case_officer', 'independent_queue_handler')
                     AND now() <@ tstzrange(r.valid_from, r.valid_to)) THEN
                RAISE EXCEPTION 'the new officer must be active staff who may accept cases' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF p_officer_id = a.officer_id THEN
                RAISE EXCEPTION 'this officer already has the case' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              -- The same rules as for everyone, for the new officer.
              PERFORM set_config('app.staff_id', p_officer_id::text, true);
              officer_sees := cases.staff_can_see(c);
              PERFORM set_config('app.staff_id', staff::text, true);
              IF NOT officer_sees THEN
                RAISE EXCEPTION 'the new officer cannot see this case' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF p_reason IS NULL OR char_length(btrim(p_reason, E' \t\r\n')) NOT BETWEEN 1 AND 1000 THEN
                RAISE EXCEPTION 'a handover gives a reason of 1 to 1000 characters' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              UPDATE cases.assignments SET ended_at = moment WHERE id = a.id;
              INSERT INTO cases.assignments (case_id, office_id, officer_id, assigned_at, accepted_at)
              VALUES (c.id, a.office_id, p_officer_id, moment, moment)
              RETURNING id INTO new_assignment;
              INSERT INTO cases.officer_handovers (case_id, from_assignment_id, to_assignment_id, reason, handed_by, handed_role, handed_at)
              VALUES (c.id, a.id, new_assignment, btrim(p_reason, E' \t\r\n'), staff, actor_role, moment)
              RETURNING id INTO handover;

              PERFORM audit.append('staff', staff, actor_role, 'case.officer_handed_over', c.id,
                'cases.officer_handovers:' || handover::text, '{}'::jsonb, p_source_ip);
              RETURN handover;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION cases.hand_over_case(uuid, uuid, text, inet) IS 'A supervisor, or the independent queue, hands a case to another officer of the same office who may accept cases and sees it (Q84).'",
            'REVOKE EXECUTE ON FUNCTION cases.hand_over_case(uuid, uuid, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.hand_over_case(uuid, uuid, text, inet) TO gms_staff',

            'ALTER TABLE cases.officer_handovers ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE cases.officer_handovers FORCE ROW LEVEL SECURITY',
            'CREATE POLICY case_visible ON cases.officer_handovers FOR SELECT TO gms_staff USING (EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = officer_handovers.case_id))',
            'GRANT SELECT ON cases.officer_handovers TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION cases.hand_over_case(uuid, uuid, text, inet)',
            'DROP TRIGGER officer_handovers_tombstone ON cases.cases',
            'DROP FUNCTION cases.officer_handovers_tombstoned()',
            'DROP TABLE cases.officer_handovers',
            'DROP FUNCTION cases.guard_officer_handover()',
        ]);
    }
};
