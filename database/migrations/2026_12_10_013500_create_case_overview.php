<?php

use App\Database\OwnerMigration;

/*
| The case workspace's Overview tab (issue #396; screen C05;
| screen-index.md C05; staff-console-map.md C05; Q157).
|
| - cases.case_overview(case), for gms_staff, on a case the person can
|   see: the internal state beside the public stage, how and by whom the
|   case was filed, its office and officer, its SLA health and the flags
|   the officer must see first. Not the filer or the map point.
| - sla.case_clock_view(case), for gms_staff, on a case the person can
|   see: each clock, with the due time it has now (holiday-aware, after
|   pauses and extensions), the share of its time used, and whether it
|   is paused now.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE FUNCTION cases.case_overview(p_case_id uuid)
            RETURNS TABLE (
                id uuid, reference text, state text, public_stage text, state_changed_at timestamptz, closure_reason text,
                primary_case_id uuid, sensitivity text, channel text, filed_by text, identity_mode text, locale text,
                is_urgent boolean, escalation_level smallint, transfer_count smallint, appeal_count smallint,
                category_id uuid, lead_office_id uuid, lead_office_name text,
                assigned_office_id uuid, officer_id uuid, officer_name text, accepted_at timestamptz,
                sla_health text, consent_missing boolean, duplicate_suspected boolean, created_at timestamptz)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases := sla.visible_case(p_case_id);
            BEGIN
              IF c.tombstoned_at IS NOT NULL THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'P0002';
              END IF;

              RETURN QUERY
                SELECT c.id, c.reference, c.state, cases.public_stage(c.state), c.state_changed_at, c.closure_reason,
                       c.primary_case_id, c.sensitivity, c.channel, c.filed_by, c.identity_mode, c.locale,
                       c.is_urgent, c.escalation_level, c.transfer_count, c.appeal_count,
                       c.category_id, c.lead_office_id, o.name,
                       a.office_id, a.officer_id, s.name, a.accepted_at,
                       sla.case_health(c.id),
                       EXISTS (SELECT 1 FROM identity.representations r
                               WHERE r.case_id = c.id AND r.consent_recorded_at IS NULL),
                       EXISTS (SELECT 1 FROM cases.duplicate_suspicions d
                               WHERE d.case_id = c.id AND d.cleared_at IS NULL),
                       c.created_at
                FROM (SELECT 1) one
                LEFT JOIN directory.offices o ON o.id = c.lead_office_id
                LEFT JOIN cases.assignments a ON a.case_id = c.id AND a.ended_at IS NULL
                LEFT JOIN access.staff_users s ON s.id = a.officer_id;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION cases.case_overview(uuid) IS 'C05 Overview: a visible case''s state beside its public stage, office, officer, SLA health and flags (Q157).'",
            'REVOKE EXECUTE ON FUNCTION cases.case_overview(uuid) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.case_overview(uuid) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION sla.case_clock_view(p_case_id uuid)
            RETURNS TABLE (
                kind text, generation smallint, started_at timestamptz, original_due_at timestamptz, due_at timestamptz,
                extension_days smallint, used_pct numeric, paused boolean, stopped_at timestamptz, met_original boolean)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases := sla.visible_case(p_case_id);
            BEGIN
              IF c.tombstoned_at IS NOT NULL THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'P0002';
              END IF;

              RETURN QUERY
                SELECT k.kind, k.generation, k.started_at, k.original_due_at,
                       CASE WHEN k.stopped_at IS NULL THEN sla.clock_due_at(k, now()) ELSE k.due_at END,
                       k.extension_days,
                       CASE WHEN k.stopped_at IS NULL THEN round(sla.clock_used_pct(k, now()), 1) END,
                       k.stopped_at IS NULL AND EXISTS (
                         SELECT 1 FROM sla.clock_pauses p WHERE p.clock_id = k.id AND p.to_at IS NULL),
                       k.stopped_at, k.met_original
                FROM sla.case_clocks k
                WHERE k.case_id = c.id
                ORDER BY k.started_at, k.kind, k.generation;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION sla.case_clock_view(uuid) IS 'C05 Overview: a visible case''s SLA clocks with the due time they have now and the share of time used (Q157).'",
            'REVOKE EXECUTE ON FUNCTION sla.case_clock_view(uuid) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION sla.case_clock_view(uuid) TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION sla.case_clock_view(uuid)',
            'DROP FUNCTION cases.case_overview(uuid)',
        ]);
    }
};
