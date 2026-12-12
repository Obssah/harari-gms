<?php

use App\Database\OwnerMigration;

/*
| Merging cases, T21 (issue #321; staff-console-map.md C08 "Merge:
| step-up"; domain-model.md §3.3; Q121). Module M3, Lane 1.
|
| - T21 needs step-up, as T12 and T22 do (ADR-0023): the grant is for
|   case.merge_case on the case being merged.
| - cases.staff_transition refuses a merge into a case the person cannot
|   see with the same 22023 as a missing or closed primary, so the refusal
|   reveals nothing about hidden cases.
| - It also refuses to merge a case that other cases are merged into
|   (55000). The citizen views follow primary_case_id one step only, so
|   those filers would be left looking at a closed, merged case. Merge the
|   other case into this one instead, or reopen the merged cases first.
| - Both checks come before cases.apply_transition, so a refused merge
|   does not spend the step-up grant.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            "UPDATE cases.transition_rules SET needs_step_up = true WHERE code = 'T21'",

            // T21 into a visible primary, and never a case others point to; everything else is as in 004800.
            self::staffTransition(self::APPEAL_AND_REOPEN.<<<'SQL'
              IF p_action = 'merge_case' THEN
                PERFORM sla.visible_case(p_case_id);
                IF p_primary_case_id IS NOT NULL AND NOT EXISTS (
                     SELECT 1 FROM cases.cases p WHERE p.id = p_primary_case_id AND cases.staff_can_see(p)) THEN
                  RAISE EXCEPTION 'a merge needs another open case' USING ERRCODE = 'invalid_parameter_value';
                END IF;
                IF EXISTS (SELECT 1 FROM cases.cases m WHERE m.primary_case_id = p_case_id) THEN
                  RAISE EXCEPTION 'other cases are merged into this one: merge into it instead' USING ERRCODE = '55000';
                END IF;
              END IF;

            SQL),
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            self::staffTransition(self::APPEAL_AND_REOPEN),
            "UPDATE cases.transition_rules SET needs_step_up = false WHERE code = 'T21'",
        ]);
    }

    /** The checks 004800 added before the call to apply_transition. */
    private const APPEAL_AND_REOPEN = <<<'SQL'
              IF p_action IN ('uphold_appeal', 'dismiss_appeal') THEN
                RAISE EXCEPTION 'an appeal decision needs its written reasons: use cases.decide_appeal' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF p_action = 'reopen_case' THEN
                DECLARE
                  c cases.cases := sla.visible_case(p_case_id);
                BEGIN
                  IF clock_timestamp() > c.closed_at + cases.reopen_window(c) THEN
                    RAISE EXCEPTION 'the reopen period has ended' USING ERRCODE = '55000';
                  END IF;
                END;
              END IF;

            SQL;

    /** cases.staff_transition as in 004800, with $extra before the call to apply_transition. */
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
