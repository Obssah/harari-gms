<?php

use App\Database\OwnerMigration;

/*
| The deadline column of the C03 queues (issue #1207; staff-console-map.md
| §4 and §28). Module M3, Lane 2.
|
| - sla.queue_deadlines(uuid[]), for gms_staff: for each of the given cases
|   the person may see (cases.staff_can_see, not tombstoned), the soonest
|   due time of its running staff clocks (first response, resolution,
|   appeal), as sla.clock_due_at gives it now; whether one of them is
|   paused; and the worst health among them (breached past the due time,
|   at_risk at the policy's at-risk share, else on_track), as
|   cases.my_work_clocks() counts it. A case with no running staff clock,
|   or one the person may not see, gives no row. At most 500 cases a call.
| - SECURITY DEFINER, because staff cannot run the clock functions or read
|   the policy versions; visibility is checked as in my_work_clocks().
| - down() drops it.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE FUNCTION sla.queue_deadlines(p_cases uuid[])
            RETURNS TABLE (case_id uuid, due_at timestamptz, paused boolean, health text)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            #variable_conflict use_column
            BEGIN
              IF coalesce(cardinality(p_cases), 0) > 500 THEN
                RAISE EXCEPTION 'at most 500 cases a call' USING ERRCODE = '22023';
              END IF;

              RETURN QUERY
              SELECT y.id, min(y.due), bool_or(y.paused),
                     CASE WHEN bool_or(y.health = 'breached') THEN 'breached'
                          WHEN bool_or(y.health = 'at_risk') THEN 'at_risk'
                          ELSE 'on_track' END
              FROM (
                SELECT c.id, x.due,
                       EXISTS (SELECT 1 FROM sla.clock_pauses p WHERE p.clock_id = k.id AND p.to_at IS NULL) AS paused,
                       CASE WHEN now() > x.due THEN 'breached'
                            WHEN x.pct >= v.at_risk_pct THEN 'at_risk'
                            ELSE 'on_track' END AS health
                FROM cases.cases c
                JOIN sla.case_clocks k ON k.case_id = c.id AND k.stopped_at IS NULL
                  AND k.kind IN ('first_response', 'resolution', 'appeal')
                JOIN sla.sla_policy_versions v ON v.id = k.policy_version_id
                CROSS JOIN LATERAL (SELECT sla.clock_due_at(k, now()) AS due, sla.clock_used_pct(k, now()) AS pct) x
                WHERE c.id = ANY (p_cases) AND c.tombstoned_at IS NULL AND cases.staff_can_see(c)
              ) y
              GROUP BY y.id;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION sla.queue_deadlines(uuid[]) IS 'C03: for each given case the person sees, the soonest due time of its running staff clocks, whether one is paused, and the worst health (issue #1207).'",
            'REVOKE EXECUTE ON FUNCTION sla.queue_deadlines(uuid[]) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION sla.queue_deadlines(uuid[]) TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION sla.queue_deadlines(uuid[])',
        ]);
    }
};
