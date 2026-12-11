<?php

use App\Database\OwnerMigration;

/*
| Claiming and reassigning appeals (issue #174; Q59; domain-model.md S9,
| T17, T18; data-model.md §3.1 cases.appeals). Module M3, Lane 2.
|
| - cases.appellate_eligible(case, staff): a current appellate-officer
|   role, active, outside the lead office (no staff scope on it), not the
|   approver of the decision appealed, and not excluded from the case.
| - cases.claim_appeal: the signed-in person, if eligible, takes an
|   appeal under review that nobody has claimed. Audited (appeal.claimed).
| - cases.reassign_appeal: the Grievance Office head hands a claimed
|   appeal under review to another eligible appellate officer. Audited
|   (appeal.reassigned).
| - cases.staff_transition: T17 and T18 only by the appellate officer
|   who claimed the appeal. The eligibility rules of apply_transition
|   still apply on top.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE FUNCTION cases.appellate_eligible(p_case cases.cases, p_staff uuid) RETURNS boolean
            LANGUAGE sql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT EXISTS (SELECT 1 FROM access.role_assignments r
                             JOIN access.staff_users s ON s.id = r.staff_user_id AND s.status = 'active'
                             WHERE r.staff_user_id = p_staff AND r.role = 'appellate_officer'
                               AND now() <@ tstzrange(r.valid_from, r.valid_to))
                 AND NOT EXISTS (SELECT 1 FROM access.staff_scopes s
                                 WHERE s.staff_user_id = p_staff AND s.office_id = p_case.lead_office_id)
                 AND NOT EXISTS (SELECT 1 FROM cases.case_exclusions e
                                 WHERE e.case_id = p_case.id AND e.staff_id = p_staff)
                 AND p_staff IS DISTINCT FROM (SELECT p.decided_by FROM cases.resolution_proposals p
                                               WHERE p.case_id = p_case.id AND p.decision = 'approved'
                                               ORDER BY p.decided_at DESC LIMIT 1)
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.appellate_eligible(cases.cases, uuid) FROM PUBLIC',

            <<<'SQL'
            CREATE FUNCTION cases.claim_appeal(p_case_id uuid, p_source_ip inet) RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases := sla.visible_case(p_case_id);
              actor uuid := access.current_staff_id();
              a cases.appeals;
            BEGIN
              SELECT * INTO a FROM cases.appeals WHERE case_id = c.id FOR UPDATE;
              IF c.state <> 'appeal' THEN
                RAISE EXCEPTION 'only an appeal under review can be claimed' USING ERRCODE = '55000';
              END IF;
              IF a.appellate_officer_id IS NOT NULL THEN
                RAISE EXCEPTION 'this appeal is already claimed' USING ERRCODE = '55000';
              END IF;
              IF NOT cases.appellate_eligible(c, actor) THEN
                RAISE EXCEPTION 'only an eligible appellate officer reviews this appeal' USING ERRCODE = '42501';
              END IF;

              UPDATE cases.appeals SET appellate_officer_id = actor WHERE id = a.id;
              PERFORM audit.append('staff', actor, 'appellate_officer', 'appeal.claimed', c.id, 'cases.appeals:' || a.id::text,
                '{}'::jsonb, p_source_ip);
              RETURN a.id;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.claim_appeal(uuid, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.claim_appeal(uuid, inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION cases.reassign_appeal(p_case_id uuid, p_officer uuid, p_source_ip inet) RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases := sla.visible_case(p_case_id);
              actor uuid := access.current_staff_id();
              a cases.appeals;
            BEGIN
              IF sla.staff_acts_as(ARRAY['grievance_office_head']) IS NULL THEN
                RAISE EXCEPTION 'only the Grievance Office head reassigns an appeal' USING ERRCODE = '42501';
              END IF;
              SELECT * INTO a FROM cases.appeals WHERE case_id = c.id FOR UPDATE;
              IF c.state <> 'appeal' THEN
                RAISE EXCEPTION 'only an appeal under review can be reassigned' USING ERRCODE = '55000';
              END IF;
              IF a.appellate_officer_id IS NULL THEN
                RAISE EXCEPTION 'this appeal is not claimed yet' USING ERRCODE = '55000';
              END IF;
              IF p_officer IS NULL OR p_officer = a.appellate_officer_id THEN
                RAISE EXCEPTION 'name another appellate officer' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF NOT cases.appellate_eligible(c, p_officer) THEN
                RAISE EXCEPTION 'only an eligible appellate officer reviews this appeal' USING ERRCODE = '42501';
              END IF;

              UPDATE cases.appeals SET appellate_officer_id = p_officer WHERE id = a.id;
              PERFORM audit.append('staff', actor, 'grievance_office_head', 'appeal.reassigned', c.id, 'cases.appeals:' || a.id::text,
                jsonb_build_object('from', a.appellate_officer_id, 'to', p_officer), p_source_ip);
              RETURN a.id;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.reassign_appeal(uuid, uuid, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.reassign_appeal(uuid, uuid, inet) TO gms_staff',

            // T17 and T18 only by the officer who claimed the appeal; everything else is as in 003700.
            self::staffTransition(<<<'SQL'
              IF p_action IN ('uphold_appeal', 'dismiss_appeal') THEN
                PERFORM sla.visible_case(p_case_id);
                IF NOT EXISTS (SELECT 1 FROM cases.appeals a
                               WHERE a.case_id = p_case_id AND a.appellate_officer_id = access.current_staff_id()) THEN
                  RAISE EXCEPTION 'only the appellate officer who claimed the appeal decides it' USING ERRCODE = '42501';
                END IF;
              END IF;

            SQL),
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            self::staffTransition(''),
            'DROP FUNCTION cases.reassign_appeal(uuid, uuid, inet)',
            'DROP FUNCTION cases.claim_appeal(uuid, inet)',
            'DROP FUNCTION cases.appellate_eligible(cases.cases, uuid)',
        ]);
    }

    /** cases.staff_transition as in 003700, with $extra before the call to apply_transition. */
    private static function staffTransition(string $extra): string
    {
        return <<<SQL
            CREATE OR REPLACE FUNCTION cases.staff_transition(
                p_case_id uuid,
                p_action text,
                p_role text,
                p_reason_code text DEFAULT NULL,
                p_closure_reason text DEFAULT NULL,
                p_office_id uuid DEFAULT NULL,
                p_primary_case_id uuid DEFAULT NULL,
                p_source_ip inet DEFAULT NULL
            ) RETURNS text
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS \$\$
            BEGIN
              IF p_action = 'request_information' THEN
                RAISE EXCEPTION 'an information request needs its question: use messaging.request_information' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF p_action = 'put_on_hold' THEN
                RAISE EXCEPTION 'a hold needs its public reason and review date: use cases.put_on_hold' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              -- T20 only after the no-reply period, and the reminders (issue #150).
              IF p_action = 'close_no_response' THEN
                PERFORM sla.visible_case(p_case_id);
                IF NOT messaging.no_reply_due(p_case_id) THEN
                  RAISE EXCEPTION 'the no-reply period has not passed, or the reminders have not gone' USING ERRCODE = '55000';
                END IF;
              END IF;
            {$extra}
              RETURN cases.apply_transition(p_case_id, p_action, 'staff', access.current_staff_id(), p_role,
                p_reason_code, p_closure_reason, p_office_id, p_primary_case_id, p_source_ip);
            END
            \$\$
            SQL;
    }
};
