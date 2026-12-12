<?php

use App\Database\OwnerMigration;

/*
| The case audit trail tab and case views (issue #394; screen C05g;
| FM-094; staff-console-map.md §2; Q156). Module M12.
|
| - audit.record_case_view(case, ip), for gms_staff: appends case.viewed
|   when the case workspace opens, on a case the person can see. The role
|   is the first case role the person holds, or none; there is no data.
| - audit.case_trail(case, before, limit), for gms_staff, on a case the
|   person can see: its events newest first, at most 200 to a page, with
|   who acted, the action and the time. Not the event's data, subject or
|   source address: those stay on the auditor's page (C20, Q88).
*/

return new class extends OwnerMigration
{
    /** The roles a viewer is recorded under, in this order (Q156). */
    private const VIEWER_ROLES = "ARRAY['case_officer', 'supervisor', 'office_head', 'triage_officer', 'independent_queue_handler', 'appellate_officer', 'grievance_office_head', 'intake_clerk', 'translator', 'auditor', 'dpo', 'president_office_viewer']";

    public function up(): void
    {
        $this->asOwner();
        $roles = self::VIEWER_ROLES;

        $this->run([
            <<<SQL
            CREATE FUNCTION audit.record_case_view(p_case_id uuid, p_source_ip inet) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS \$\$
            DECLARE
              c cases.cases := sla.visible_case(p_case_id);
            BEGIN
              IF c.tombstoned_at IS NOT NULL THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'P0002';
              END IF;

              PERFORM audit.append('staff', access.current_staff_id(), sla.staff_acts_as({$roles}), 'case.viewed', c.id,
                'cases.cases:' || c.id::text, '{}'::jsonb, p_source_ip);
            END
            \$\$
            SQL,
            'REVOKE EXECUTE ON FUNCTION audit.record_case_view(uuid, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION audit.record_case_view(uuid, inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION audit.case_trail(p_case_id uuid, p_before bigint, p_limit integer)
            RETURNS TABLE (id bigint, occurred_at timestamptz, actor_kind text, actor_ref uuid, actor_name text, actor_role text, action text)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases := sla.visible_case(p_case_id);
            BEGIN
              IF p_limit IS NULL OR p_limit NOT BETWEEN 1 AND 200 THEN
                RAISE EXCEPTION 'a page holds 1 to 200 events' USING ERRCODE = '22023';
              END IF;

              RETURN QUERY
                SELECT e.id, e.occurred_at, e.actor_kind, e.actor_ref,
                       CASE WHEN e.actor_kind = 'staff' THEN s.name END,
                       e.actor_role, e.action
                FROM audit.events e
                LEFT JOIN access.staff_users s ON s.id = e.actor_ref
                WHERE e.case_id = c.id
                  AND (p_before IS NULL OR e.id < p_before)
                ORDER BY e.id DESC
                LIMIT p_limit;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION audit.case_trail(uuid, bigint, integer) IS 'C05g: a visible case''s audit events, newest first, without their data, subject or source address (Q156).'",
            'REVOKE EXECUTE ON FUNCTION audit.case_trail(uuid, bigint, integer) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION audit.case_trail(uuid, bigint, integer) TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION audit.case_trail(uuid, bigint, integer)',
            'DROP FUNCTION audit.record_case_view(uuid, inet)',
        ]);
    }
};
