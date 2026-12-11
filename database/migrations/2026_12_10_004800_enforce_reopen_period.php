<?php

use App\Database\OwnerMigration;

/*
| The reopen period of T22 (issue #184; domain-model.md T22;
| sla-escalation.md §1 "Reopen period", A28). Module M3, Lane 2.
|
| - cases.reopen_window(case): the case's own reopen period, from the SLA
|   policy version it was registered with (reopen_days), or 90 days, as
|   for the rating and appeal windows (#131).
| - cases.staff_transition refuses reopen_case once closed_at plus the
|   window has passed, before the step-up grant is spent. A case the
|   person cannot see is reported as not found first.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE FUNCTION cases.reopen_window(p_case cases.cases) RETURNS interval
            LANGUAGE sql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT coalesce(
                (SELECT make_interval(days => v.reopen_days) FROM sla.sla_policy_versions v WHERE v.id = p_case.sla_policy_version_id),
                interval '90 days')
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.reopen_window(cases.cases) FROM PUBLIC',

            // T22 only within the reopen period; everything else is as in 004500.
            self::staffTransition(<<<'SQL'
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

            SQL),
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            self::staffTransition(<<<'SQL'
              IF p_action IN ('uphold_appeal', 'dismiss_appeal') THEN
                RAISE EXCEPTION 'an appeal decision needs its written reasons: use cases.decide_appeal' USING ERRCODE = 'invalid_parameter_value';
              END IF;

            SQL),
            'DROP FUNCTION cases.reopen_window(cases.cases)',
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
