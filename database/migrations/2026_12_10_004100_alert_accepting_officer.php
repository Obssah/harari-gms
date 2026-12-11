<?php

use App\Database\OwnerMigration;

/*
| L0 alerts go to the officer who accepted the case (issue #168; Q50;
| sla-escalation.md §5). Module M4, Lane 2.
|
| sla.escalation_candidates: at L0, once someone accepted the case's open
| assignment (#164), only that person is alerted. Until then, the rule of
| 002800 stands: every case officer of the lead office, the
| independent-queue handlers, or the triage officers. If the accepting
| officer is excluded, no longer active or holds no current role, nobody
| is left at L0 and the alert climbs (rule 8).
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE OR REPLACE FUNCTION sla.escalation_candidates(p_case cases.cases, p_level smallint) RETURNS SETOF uuid
            LANGUAGE sql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT DISTINCT a.staff_user_id
              FROM access.role_assignments a
              JOIN access.staff_users s ON s.id = a.staff_user_id AND s.status = 'active'
              WHERE now() <@ tstzrange(a.valid_from, a.valid_to)
                AND CASE
                  -- L0, once someone accepted the open assignment: only them (Q50, #168)
                  WHEN p_level = 0 AND EXISTS (SELECT 1 FROM cases.assignments x
                         WHERE x.case_id = p_case.id AND x.ended_at IS NULL AND x.officer_id IS NOT NULL)
                    THEN EXISTS (SELECT 1 FROM cases.assignments x
                         WHERE x.case_id = p_case.id AND x.ended_at IS NULL AND x.officer_id = a.staff_user_id)
                  -- senior-official cases stay in the independent queue
                  WHEN p_case.sensitivity = 'senior_official' THEN CASE p_level
                    WHEN 0 THEN a.role = 'independent_queue_handler'
                    WHEN 3 THEN a.role = 'grievance_office_head'
                    ELSE a.role = 'supervisor' AND a.scope_kind = 'independent_queue' END
                  -- not yet routed: triage
                  WHEN p_case.state IN ('registered', 'triage') OR p_case.lead_office_id IS NULL THEN CASE p_level
                    WHEN 0 THEN a.role = 'triage_officer'
                    WHEN 1 THEN a.role = 'supervisor' AND a.scope_kind = 'region'
                    ELSE a.role = 'grievance_office_head' END
                  ELSE CASE p_level
                    WHEN 0 THEN a.role = 'case_officer' AND a.scope_kind = 'office' AND a.scope_id = p_case.lead_office_id
                    WHEN 1 THEN a.role = 'supervisor' AND a.scope_kind = 'office' AND a.scope_id = p_case.lead_office_id
                    WHEN 2 THEN a.role = 'office_head' AND a.scope_kind = 'office' AND a.scope_id = p_case.lead_office_id
                    ELSE a.role = 'grievance_office_head' END
                END
            $$
            SQL,
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE OR REPLACE FUNCTION sla.escalation_candidates(p_case cases.cases, p_level smallint) RETURNS SETOF uuid
            LANGUAGE sql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT DISTINCT a.staff_user_id
              FROM access.role_assignments a
              JOIN access.staff_users s ON s.id = a.staff_user_id AND s.status = 'active'
              WHERE now() <@ tstzrange(a.valid_from, a.valid_to)
                AND CASE
                  -- senior-official cases stay in the independent queue
                  WHEN p_case.sensitivity = 'senior_official' THEN CASE p_level
                    WHEN 0 THEN a.role = 'independent_queue_handler'
                    WHEN 3 THEN a.role = 'grievance_office_head'
                    ELSE a.role = 'supervisor' AND a.scope_kind = 'independent_queue' END
                  -- not yet routed: triage
                  WHEN p_case.state IN ('registered', 'triage') OR p_case.lead_office_id IS NULL THEN CASE p_level
                    WHEN 0 THEN a.role = 'triage_officer'
                    WHEN 1 THEN a.role = 'supervisor' AND a.scope_kind = 'region'
                    ELSE a.role = 'grievance_office_head' END
                  ELSE CASE p_level
                    WHEN 0 THEN a.role = 'case_officer' AND a.scope_kind = 'office' AND a.scope_id = p_case.lead_office_id
                    WHEN 1 THEN a.role = 'supervisor' AND a.scope_kind = 'office' AND a.scope_id = p_case.lead_office_id
                    WHEN 2 THEN a.role = 'office_head' AND a.scope_kind = 'office' AND a.scope_id = p_case.lead_office_id
                    ELSE a.role = 'grievance_office_head' END
                END
            $$
            SQL,
        ]);
    }
};
