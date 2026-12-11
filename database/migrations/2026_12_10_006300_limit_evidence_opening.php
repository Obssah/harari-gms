<?php

use App\Database\OwnerMigration;

/*
| Who opens evidence (issue #216; staff-console-map.md §3.2 ViewSafeCopy
| and DownloadOriginal; ADR-0011; Q76). Module M6, Lane 1.
|
| - evidence.record_access now also asks that the person be the officer
|   with the open assignment on the case and an active account, a
|   supervisor in force, or the appellate officer who holds the case's
|   appeal, with that role in force. Anyone else who can see the case is
|   refused (42501); anyone who cannot is still told there is no such
|   evidence.
| - down() puts the function back, byte for byte.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            self::recordAccess("\n".<<<'SQL'
              IF NOT EXISTS (SELECT 1 FROM cases.assignments a
                             JOIN access.staff_users s ON s.id = a.officer_id AND s.status = 'active'
                             WHERE a.case_id = c.id AND a.ended_at IS NULL AND a.officer_id = staff)
                 AND sla.staff_acts_as(ARRAY['supervisor']) IS NULL
                 AND NOT (EXISTS (SELECT 1 FROM cases.appeals p WHERE p.case_id = c.id AND p.appellate_officer_id = staff)
                          AND sla.staff_acts_as(ARRAY['appellate_officer']) IS NOT NULL) THEN
                RAISE EXCEPTION 'only the assigned officer, a supervisor or the appellate officer opens evidence' USING ERRCODE = 'insufficient_privilege';
              END IF;
            SQL),
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([self::recordAccess('')]);
    }

    /** evidence.record_access as in 2026_12_10_001300, with $extra after the check that the person can see the case. */
    private static function recordAccess(string $extra): string
    {
        return <<<SQL
            CREATE OR REPLACE FUNCTION evidence.record_access(p_evidence_id uuid, p_event text, p_reason text, p_source_ip inet)
            RETURNS TABLE (copy text, object_key text, wrapped_dek text, filename_enc text, mime_type text, sha256 bytea)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS \$\$
            DECLARE
              e evidence.evidence_items;
              c cases.cases;
              staff uuid := access.current_staff_id();
              grant_id uuid;
            BEGIN
              IF p_event NOT IN ('viewed', 'downloaded') THEN
                RAISE EXCEPTION 'staff view or download evidence' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              SELECT * INTO e FROM evidence.evidence_items WHERE id = p_evidence_id;
              SELECT * INTO c FROM cases.cases WHERE id = e.case_id;
              IF e.id IS NULL OR staff IS NULL OR NOT cases.staff_can_see(c) THEN
                RAISE EXCEPTION 'no such evidence' USING ERRCODE = 'no_data_found';
              END IF;{$extra}
              IF e.scan_status <> 'clean' THEN
                RAISE EXCEPTION 'only a clean item can be opened' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;
              IF p_event = 'viewed' AND e.safe_object_key IS NULL THEN
                RAISE EXCEPTION 'this item has no safe copy to view; download the original' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              IF p_event = 'downloaded' THEN
                grant_id := access.use_step_up('evidence.download', e.case_id);
              END IF;

              INSERT INTO evidence.custody_events (evidence_id, event, actor_kind, actor_staff_id, reason, step_up_grant_id)
              VALUES (e.id, p_event, 'staff', staff, p_reason, grant_id);

              PERFORM audit.append('staff', staff, NULL, 'evidence.' || p_event, e.case_id, 'evidence.evidence_items:' || e.id::text,
                jsonb_strip_nulls(jsonb_build_object(
                  'copy', CASE WHEN p_event = 'viewed' THEN 'safe' ELSE 'original' END,
                  'reason', p_reason, 'step_up_grant_id', grant_id::text)), p_source_ip);

              IF p_event = 'viewed' THEN
                RETURN QUERY SELECT 'safe'::text, e.safe_object_key, e.safe_wrapped_dek, e.filename_enc, e.safe_mime_type, e.safe_sha256;
              ELSE
                RETURN QUERY SELECT 'original'::text, e.object_key, e.wrapped_dek, e.filename_enc, e.mime_type, e.sha256;
              END IF;
            END
            \$\$
            SQL;
    }
};
