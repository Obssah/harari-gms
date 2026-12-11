<?php

use App\Database\OwnerMigration;

/*
| SLA health of a case, for the staff queue "At risk / breached" (issue
| #170; staff-console-map.md §4; sla-escalation.md §1.3). Module M4,
| Lane 2.
|
| sla.case_health(case): the worst health of the case's running staff
| clocks (first response, resolution, appeal decision; the rating window
| is the citizen's, not a staff deadline):
|   breached  now is past the deadline the clock would have if its open
|             pauses ended now (as the escalation ladder reads it)
|   at_risk   the policy's at-risk share of the allowed time is used,
|             paused time left out (as SlaHealth)
|   on_track  otherwise
| NULL when no staff clock runs, or when the signed-in person may not see
| the case. SECURITY DEFINER because staff cannot run the clock functions
| themselves; it answers only for a case cases.staff_can_see() allows.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE FUNCTION sla.case_health(p_case uuid) RETURNS text
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT CASE
                       WHEN bool_or(now() > sla.clock_due_at(k, now())) THEN 'breached'
                       WHEN bool_or(sla.clock_used_pct(k, now()) >= v.at_risk_pct) THEN 'at_risk'
                       ELSE 'on_track' END
              FROM cases.cases c
              JOIN sla.case_clocks k ON k.case_id = c.id AND k.stopped_at IS NULL
                AND k.kind IN ('first_response', 'resolution', 'appeal')
              JOIN sla.sla_policy_versions v ON v.id = k.policy_version_id
              WHERE c.id = p_case AND cases.staff_can_see(c)
              HAVING count(*) > 0
            $$
            SQL,
            "COMMENT ON FUNCTION sla.case_health(uuid) IS 'The worst SLA health (on_track, at_risk, breached) of the case''s running staff clocks; NULL when none runs or the signed-in person may not see the case (sla-escalation.md §1.3).'",
            'REVOKE EXECUTE ON FUNCTION sla.case_health(uuid) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION sla.case_health(uuid) TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION sla.case_health(uuid)',
        ]);
    }
};
