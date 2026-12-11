<?php

use App\Database\OwnerMigration;

/*
| The audit log page (issue #240; staff-console-map.md C20; domain-model.md
| §7 Auditor; ADR-0023; Q88). Module M12, Lane 1.
|
| - audit.search_events(actor, case, action, from, to, before, limit),
|   for gms_staff who review the audit (auditor, DPO in force): the
|   events that match, newest first, a page at a time (at most 200).
|   It reads audit.events as the caller, so the table's own policy
|   decides which events show: a case's events only while the person
|   sees the case (scope, independent queue, exclusions); others only to
|   reviewers.
| - audit.export_events(from, to, actor, case, action), the same rows
|   oldest first for a range of at most 31 days and at most 10 000 rows,
|   after a step-up for audit.export that names no case. The action
|   writes the audit.exported event in the same transaction.
| - Neither returns the hash chain; its status is the verify job's.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE FUNCTION audit.search_events(
              p_actor uuid, p_case_id uuid, p_action text, p_from timestamptz, p_to timestamptz, p_before bigint, p_limit integer
            ) RETURNS TABLE (id bigint, occurred_at timestamptz, actor_kind text, actor_ref uuid, actor_role text, action text,
                             case_id uuid, subject text, data jsonb, source_ip inet)
            LANGUAGE plpgsql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF NOT audit.staff_reviews_audit() THEN
                RAISE EXCEPTION 'only an auditor or the DPO reads the audit log' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF p_limit IS NULL OR p_limit NOT BETWEEN 1 AND 200 THEN
                RAISE EXCEPTION 'a page holds 1 to 200 events' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF p_from > p_to THEN
                RAISE EXCEPTION 'the range ends before it starts' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              RETURN QUERY
              SELECT e.id, e.occurred_at, e.actor_kind, e.actor_ref, e.actor_role, e.action, e.case_id, e.subject, e.data, e.source_ip
              FROM audit.events e
              WHERE (p_actor IS NULL OR e.actor_ref = p_actor)
                AND (p_case_id IS NULL OR e.case_id = p_case_id)
                AND (p_action IS NULL OR e.action = p_action OR starts_with(e.action, p_action || '.'))
                AND (p_from IS NULL OR e.occurred_at >= p_from)
                AND (p_to IS NULL OR e.occurred_at < p_to)
                AND (p_before IS NULL OR e.id < p_before)
              ORDER BY e.id DESC
              LIMIT p_limit;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION audit.search_events(uuid, uuid, text, timestamptz, timestamptz, bigint, integer) IS 'C20: audit events matching the filters, newest first, as the caller may read them (Q88).'",
            'REVOKE EXECUTE ON FUNCTION audit.search_events(uuid, uuid, text, timestamptz, timestamptz, bigint, integer) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION audit.search_events(uuid, uuid, text, timestamptz, timestamptz, bigint, integer) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION audit.export_events(p_from timestamptz, p_to timestamptz, p_actor uuid, p_case_id uuid, p_action text)
            RETURNS TABLE (id bigint, occurred_at timestamptz, actor_kind text, actor_ref uuid, actor_role text, action text,
                           case_id uuid, subject text, data jsonb, source_ip inet)
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              found_rows bigint;
            BEGIN
              IF NOT audit.staff_reviews_audit() THEN
                RAISE EXCEPTION 'only an auditor or the DPO exports the audit log' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF p_from IS NULL OR p_to IS NULL OR p_from >= p_to OR p_to - p_from > interval '31 days' THEN
                RAISE EXCEPTION 'an export covers a range of at most 31 days' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              PERFORM access.use_step_up('audit.export', NULL);

              SELECT count(*) INTO found_rows
              FROM audit.events e
              WHERE (p_actor IS NULL OR e.actor_ref = p_actor)
                AND (p_case_id IS NULL OR e.case_id = p_case_id)
                AND (p_action IS NULL OR e.action = p_action OR starts_with(e.action, p_action || '.'))
                AND e.occurred_at >= p_from AND e.occurred_at < p_to;
              IF found_rows > 10000 THEN
                RAISE EXCEPTION 'more than 10 000 events: narrow the export' USING ERRCODE = 'program_limit_exceeded';
              END IF;

              RETURN QUERY
              SELECT e.id, e.occurred_at, e.actor_kind, e.actor_ref, e.actor_role, e.action, e.case_id, e.subject, e.data, e.source_ip
              FROM audit.events e
              WHERE (p_actor IS NULL OR e.actor_ref = p_actor)
                AND (p_case_id IS NULL OR e.case_id = p_case_id)
                AND (p_action IS NULL OR e.action = p_action OR starts_with(e.action, p_action || '.'))
                AND e.occurred_at >= p_from AND e.occurred_at < p_to
              ORDER BY e.id;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION audit.export_events(timestamptz, timestamptz, uuid, uuid, text) IS 'C20 ExportAudit: at most 31 days and 10 000 events, after a step-up, as the caller may read them (Q88).'",
            'REVOKE EXECUTE ON FUNCTION audit.export_events(timestamptz, timestamptz, uuid, uuid, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION audit.export_events(timestamptz, timestamptz, uuid, uuid, text) TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION audit.export_events(timestamptz, timestamptz, uuid, uuid, text)',
            'DROP FUNCTION audit.search_events(uuid, uuid, text, timestamptz, timestamptz, bigint, integer)',
        ]);
    }
};
