<?php

use App\Database\OwnerMigration;

/*
| Suspected duplicates (issue #224; staff-console-map.md C06
| MarkDuplicateSuspected; domain-model.md §1, §3 "duplicate suspected";
| Q80). Module M3, Lane 1.
|
| - cases.duplicate_suspicions: a case suspected of duplicating another
|   (its original), who marked it, in which role and why. One open
|   suspicion per pair of cases, whichever way round. Never deleted;
|   cleared once, with a reason.
| - cases.mark_duplicate_suspected(case, original, reason, ip), for
|   gms_staff: triage, the officer or their seniors (as SetUrgent, Q64),
|   who can see both cases. The suspected case is open (not resolved or
|   closed); the original may be in any state. Neither is tombstoned.
|   The case gets the flag duplicate_suspected.
| - cases.clear_duplicate_suspicion(suspicion, reason, ip): a supervisor
|   or above, who can see both cases. The flag goes once the case has no
|   open suspicion left.
| - Audited on the suspected case only, as case.duplicate_suspected and
|   case.duplicate_cleared, without the reason: the original does not
|   change.
| - Staff read a suspicion only when they can see both of its cases, so
|   it never shows that a hidden case exists (staff-console-map.md, leak
|   tests).
*/

return new class extends OwnerMigration
{
    /** The roles that mark a suspected duplicate (Q80, as SetUrgent in Q64). */
    private const MARKERS = "ARRAY['triage_officer', 'case_officer', 'independent_queue_handler', 'supervisor', 'office_head', 'grievance_office_head']";

    /** The roles that clear one (Q80). */
    private const CLEARERS = "ARRAY['supervisor', 'office_head', 'grievance_office_head']";

    public function up(): void
    {
        $this->asOwner();
        $markers = self::MARKERS;
        $clearers = self::CLEARERS;

        $this->run([
            <<<'SQL'
            CREATE TABLE cases.duplicate_suspicions (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                case_id uuid NOT NULL REFERENCES cases.cases (id),
                original_case_id uuid NOT NULL REFERENCES cases.cases (id),
                reason text NOT NULL CHECK (char_length(btrim(reason, E' \t\r\n')) BETWEEN 1 AND 1000),
                marked_by uuid NOT NULL REFERENCES access.staff_users (id),
                marked_role text NOT NULL,
                marked_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                cleared_by uuid REFERENCES access.staff_users (id),
                cleared_role text,
                cleared_at timestamptz,
                clear_reason text CHECK (char_length(btrim(clear_reason, E' \t\r\n')) BETWEEN 1 AND 1000),
                CONSTRAINT duplicate_suspicions_not_of_itself CHECK (case_id <> original_case_id),
                CONSTRAINT duplicate_suspicions_cleared CHECK (
                  (cleared_by IS NULL) = (cleared_at IS NULL) AND (cleared_at IS NULL) = (clear_reason IS NULL)
                  AND (cleared_at IS NULL) = (cleared_role IS NULL)),
                CONSTRAINT duplicate_suspicions_cleared_after CHECK (cleared_at IS NULL OR cleared_at >= marked_at)
            )
            SQL,
            "COMMENT ON TABLE cases.duplicate_suspicions IS 'Cases suspected of duplicating another (staff-console-map.md C06; Q80). Never deleted; cleared once.'",
            'CREATE UNIQUE INDEX duplicate_suspicions_one_open ON cases.duplicate_suspicions (least(case_id, original_case_id), greatest(case_id, original_case_id)) WHERE cleared_at IS NULL',
            'CREATE INDEX duplicate_suspicions_case_idx ON cases.duplicate_suspicions (case_id)',
            'CREATE INDEX duplicate_suspicions_original_idx ON cases.duplicate_suspicions (original_case_id)',

            // Never deleted; cleared once, and nothing else changes.
            <<<'SQL'
            CREATE FUNCTION cases.guard_duplicate_suspicion() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'duplicate suspicions are never deleted' USING ERRCODE = '55000';
              END IF;
              IF (NEW.id, NEW.case_id, NEW.original_case_id, NEW.reason, NEW.marked_by, NEW.marked_role, NEW.marked_at)
                   IS DISTINCT FROM (OLD.id, OLD.case_id, OLD.original_case_id, OLD.reason, OLD.marked_by, OLD.marked_role, OLD.marked_at)
                 OR OLD.cleared_at IS NOT NULL THEN
                RAISE EXCEPTION 'a duplicate suspicion is only cleared, once' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            'CREATE TRIGGER guard_duplicate_suspicion BEFORE UPDATE OR DELETE ON cases.duplicate_suspicions FOR EACH ROW EXECUTE FUNCTION cases.guard_duplicate_suspicion()',

            <<<SQL
            CREATE FUNCTION cases.mark_duplicate_suspected(p_case_id uuid, p_original_id uuid, p_reason text, p_source_ip inet) RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS \$\$
            DECLARE
              a cases.cases;
              b cases.cases;
              staff uuid := access.current_staff_id();
              actor_role text;
              suspicion uuid;
            BEGIN
              SELECT * INTO a FROM cases.cases WHERE id = p_case_id FOR UPDATE;
              SELECT * INTO b FROM cases.cases WHERE id = p_original_id;
              IF a.id IS NULL OR b.id IS NULL OR staff IS NULL
                 OR NOT cases.staff_can_see(a) OR NOT cases.staff_can_see(b)
                 OR a.tombstoned_at IS NOT NULL OR b.tombstoned_at IS NOT NULL THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'P0002';
              END IF;
              actor_role := sla.staff_acts_as({$markers});
              IF actor_role IS NULL THEN
                RAISE EXCEPTION 'only triage, the officer or their seniors mark a suspected duplicate' USING ERRCODE = '42501';
              END IF;
              IF a.id = b.id THEN
                RAISE EXCEPTION 'a case does not duplicate itself' USING ERRCODE = '22023';
              END IF;
              IF a.state IN ('resolved', 'closed') THEN
                RAISE EXCEPTION 'only an open case is marked as a suspected duplicate' USING ERRCODE = '55000';
              END IF;
              IF p_reason IS NULL OR char_length(btrim(p_reason, E' \\t\\r\\n')) NOT BETWEEN 1 AND 1000 THEN
                RAISE EXCEPTION 'the reason has 1 to 1000 characters' USING ERRCODE = '22023';
              END IF;
              IF EXISTS (SELECT 1 FROM cases.duplicate_suspicions s
                         WHERE s.cleared_at IS NULL
                           AND least(s.case_id, s.original_case_id) = least(a.id, b.id)
                           AND greatest(s.case_id, s.original_case_id) = greatest(a.id, b.id)) THEN
                RAISE EXCEPTION 'these cases are already suspected duplicates' USING ERRCODE = '55000';
              END IF;

              INSERT INTO cases.duplicate_suspicions (case_id, original_case_id, reason, marked_by, marked_role)
              VALUES (a.id, b.id, btrim(p_reason, E' \\t\\r\\n'), staff, actor_role)
              RETURNING id INTO suspicion;
              UPDATE cases.cases SET flags = array_append(flags, 'duplicate_suspected')
               WHERE id = a.id AND NOT ('duplicate_suspected' = ANY (flags));

              PERFORM audit.append('staff', staff, actor_role, 'case.duplicate_suspected', a.id,
                'cases.duplicate_suspicions:' || suspicion::text, '{}'::jsonb, p_source_ip);
              RETURN suspicion;
            END
            \$\$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.mark_duplicate_suspected(uuid, uuid, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.mark_duplicate_suspected(uuid, uuid, text, inet) TO gms_staff',

            <<<SQL
            CREATE FUNCTION cases.clear_duplicate_suspicion(p_suspicion_id uuid, p_reason text, p_source_ip inet) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS \$\$
            DECLARE
              s cases.duplicate_suspicions;
              a cases.cases;
              b cases.cases;
              staff uuid := access.current_staff_id();
              actor_role text;
            BEGIN
              SELECT * INTO s FROM cases.duplicate_suspicions WHERE id = p_suspicion_id;
              SELECT * INTO a FROM cases.cases WHERE id = s.case_id FOR UPDATE;
              SELECT * INTO b FROM cases.cases WHERE id = s.original_case_id;
              IF s.id IS NULL OR staff IS NULL OR NOT cases.staff_can_see(a) OR NOT cases.staff_can_see(b)
                 OR a.tombstoned_at IS NOT NULL OR b.tombstoned_at IS NOT NULL THEN
                RAISE EXCEPTION 'no such suspicion' USING ERRCODE = 'P0002';
              END IF;
              actor_role := sla.staff_acts_as({$clearers});
              IF actor_role IS NULL THEN
                RAISE EXCEPTION 'clearing a suspected duplicate needs a supervisor' USING ERRCODE = '42501';
              END IF;
              SELECT * INTO s FROM cases.duplicate_suspicions WHERE id = s.id FOR UPDATE;
              IF s.cleared_at IS NOT NULL THEN
                RAISE EXCEPTION 'this suspicion is already cleared' USING ERRCODE = '55000';
              END IF;
              IF p_reason IS NULL OR char_length(btrim(p_reason, E' \\t\\r\\n')) NOT BETWEEN 1 AND 1000 THEN
                RAISE EXCEPTION 'the reason has 1 to 1000 characters' USING ERRCODE = '22023';
              END IF;

              UPDATE cases.duplicate_suspicions
                 SET cleared_by = staff, cleared_role = actor_role, cleared_at = clock_timestamp(),
                     clear_reason = btrim(p_reason, E' \\t\\r\\n')
               WHERE id = s.id;
              UPDATE cases.cases SET flags = array_remove(flags, 'duplicate_suspected')
               WHERE id = a.id
                 AND NOT EXISTS (SELECT 1 FROM cases.duplicate_suspicions o WHERE o.case_id = a.id AND o.cleared_at IS NULL);

              PERFORM audit.append('staff', staff, actor_role, 'case.duplicate_cleared', a.id,
                'cases.duplicate_suspicions:' || s.id::text, '{}'::jsonb, p_source_ip);
            END
            \$\$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.clear_duplicate_suspicion(uuid, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.clear_duplicate_suspicion(uuid, text, inet) TO gms_staff',

            'ALTER TABLE cases.duplicate_suspicions ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE cases.duplicate_suspicions FORCE ROW LEVEL SECURITY',
            <<<'SQL'
            CREATE POLICY both_visible ON cases.duplicate_suspicions FOR SELECT TO gms_staff
                USING (EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = duplicate_suspicions.case_id)
                       AND EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = duplicate_suspicions.original_case_id))
            SQL,
            'GRANT SELECT ON cases.duplicate_suspicions TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            "UPDATE cases.cases SET flags = array_remove(flags, 'duplicate_suspected') WHERE 'duplicate_suspected' = ANY (flags)",
            'DROP FUNCTION cases.clear_duplicate_suspicion(uuid, text, inet)',
            'DROP FUNCTION cases.mark_duplicate_suspected(uuid, uuid, text, inet)',
            'DROP TABLE cases.duplicate_suspicions',
            'DROP FUNCTION cases.guard_duplicate_suspicion()',
        ]);
    }
};
