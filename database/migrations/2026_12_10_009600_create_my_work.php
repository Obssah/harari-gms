<?php

use App\Database\OwnerMigration;

/*
| My work (screen C02; issue #303; staff-console-map.md C02;
| sla-escalation.md §1.3, §3; Q112).
|
| - cases.my_work_clocks(): for a case officer, independent queue
|   handler, triage officer, supervisor or office head in force (else
|   42501), every running staff clock (first response, resolution,
|   appeal) of the open, non-tombstoned cases they accepted and still
|   see, with its due time, the share of its time used, its health
|   (on_track, at_risk at the policy's at-risk share, breached past the
|   due time) and whether an interim reply is due: a resolution clock at
|   risk or breached that has no interim reply yet (sla-escalation.md §3,
|   §5.1). Soonest due first. The staff site gives the rest of C02 (the
|   queue counts and "Escalated to me") from the queue tabs (#166, #170).
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE FUNCTION cases.my_work_clocks()
            RETURNS TABLE (case_id uuid, reference text, state text, clock_kind text, due_at timestamptz,
                           used_pct numeric, health text, interim_reply_due boolean)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            #variable_conflict use_column
            BEGIN
              IF sla.staff_acts_as(ARRAY['case_officer', 'independent_queue_handler', 'triage_officer',
                                         'supervisor', 'office_head']) IS NULL THEN
                RAISE EXCEPTION 'my work is for case-handling staff' USING ERRCODE = '42501';
              END IF;

              RETURN QUERY
              SELECT y.id, y.reference, y.state, y.kind, y.due, round(y.pct, 1), y.health,
                     y.kind = 'resolution' AND y.health <> 'on_track'
                       AND NOT EXISTS (SELECT 1 FROM sla.interim_replies r WHERE r.clock_id = y.clock_id)
              FROM (
                SELECT c.id, c.reference, c.state, k.kind, k.id AS clock_id, x.due, x.pct,
                       CASE WHEN now() > x.due THEN 'breached'
                            WHEN x.pct >= v.at_risk_pct THEN 'at_risk'
                            ELSE 'on_track' END AS health
                FROM cases.cases c
                JOIN cases.assignments a ON a.case_id = c.id AND a.ended_at IS NULL
                  AND a.officer_id = access.current_staff_id()
                JOIN sla.case_clocks k ON k.case_id = c.id AND k.stopped_at IS NULL
                  AND k.kind IN ('first_response', 'resolution', 'appeal')
                JOIN sla.sla_policy_versions v ON v.id = k.policy_version_id
                CROSS JOIN LATERAL (SELECT sla.clock_due_at(k, now()) AS due, sla.clock_used_pct(k, now()) AS pct) x
                WHERE c.state <> 'closed' AND c.tombstoned_at IS NULL AND cases.staff_can_see(c)
              ) y
              ORDER BY y.due, y.reference, y.kind;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION cases.my_work_clocks() IS 'C02: the running staff clocks of the signed-in officer''s accepted open cases, soonest due first, with health and whether an interim reply is due (Q112).'",
            'REVOKE EXECUTE ON FUNCTION cases.my_work_clocks() FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.my_work_clocks() TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION cases.my_work_clocks()',
        ]);
    }
};
