<?php

use App\Database\OwnerMigration;

/*
| The case page shows when a clock change is waiting (screen C05; issue
| #538; sla-escalation.md §2.3; Q67). Module M3, Lane 1.
|
| - sla.clock_change_waiting(case) says whether a clock change is waiting
|   on a case the person sees: its resolution clock runs, and the policy
|   of its category and urgent flag as they stood when it was registered
|   is a version other than its own. The same test
|   sla.confirm_clock_change makes.
| - sla.policy_version_at stays private: the new function calls it as
|   its owner, and answers NULL for a case the person does not see.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE FUNCTION sla.clock_change_waiting(p_case_id uuid) RETURNS boolean
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT EXISTS (SELECT 1 FROM sla.case_clocks k
                             WHERE k.case_id = c.id AND k.kind = 'resolution' AND k.stopped_at IS NULL)
                     AND v.id IS NOT NULL AND v.id IS DISTINCT FROM c.sla_policy_version_id
              FROM cases.cases c
              LEFT JOIN LATERAL (SELECT sla.policy_version_at(c.category_id, c.is_urgent, c.created_at) AS id) v ON true
              WHERE c.id = p_case_id AND c.tombstoned_at IS NULL AND cases.staff_can_see(c)
            $$
            SQL,
            "COMMENT ON FUNCTION sla.clock_change_waiting(uuid) IS 'Whether a clock change waits on a case the person sees (issue #538; Q67); NULL for any other case.'",
            'REVOKE EXECUTE ON FUNCTION sla.clock_change_waiting(uuid) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION sla.clock_change_waiting(uuid) TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run(['DROP FUNCTION sla.clock_change_waiting(uuid)']);
    }
};
