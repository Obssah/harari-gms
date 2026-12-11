<?php

use App\Database\OwnerMigration;

/*
| Evidence added by staff (issue #214; staff-console-map.md §3.2
| UploadEvidence; data-model.md §3.5; ADR-0011; Q75). Module M6.
|
| - evidence.staff_add_evidence(...), for gms_staff, records a file that a
|   member of staff adds to a case: a document gathered in the
|   investigation, or a paper form scanned at a walk-in desk. Only the
|   case's assigned officer (the open assignment they accepted) or a
|   supervisor may add one, on a case they can see and are not excluded
|   from, while the case is open, with an active account.
| - The item takes the same path as a citizen's: the object waits in
|   quarantine, and only a clean item can be opened. The custody event
|   "uploaded" names the member of staff, and the audit event
|   evidence.uploaded their role.
| - Kinds: file or paper_scan; voice notes come from citizens only. Staff
|   files do not count against the citizen's cap (A12); they have their
|   own, evidence.staff_file_cap(), 50 per case (Q75).
| - The citizen site lists no evidence, so nothing a member of staff adds
|   is shown to the filer.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            'CREATE FUNCTION evidence.staff_file_cap() RETURNS integer LANGUAGE sql IMMUTABLE AS $$ SELECT 50 $$',
            "COMMENT ON FUNCTION evidence.staff_file_cap() IS 'Q75: the most files staff may add to one case.'",

            <<<'SQL'
            CREATE FUNCTION evidence.staff_add_evidence(
                p_case_id uuid,
                p_kind text,
                p_object_key text,
                p_filename_enc text,
                p_mime_type text,
                p_size_bytes bigint,
                p_sha256 bytea,
                p_wrapped_dek text,
                p_source_ip inet
            ) RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              staff uuid := access.current_staff_id();
              c cases.cases;
              actor_role text;
              item uuid;
            BEGIN
              SELECT * INTO c FROM cases.cases WHERE id = p_case_id FOR UPDATE;
              IF c.id IS NULL OR staff IS NULL OR NOT cases.staff_can_see(c) THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'no_data_found';
              END IF;

              IF EXISTS (SELECT 1 FROM cases.assignments a JOIN access.staff_users s ON s.id = a.officer_id
                         WHERE a.case_id = c.id AND a.ended_at IS NULL AND a.officer_id = staff AND s.status = 'active') THEN
                actor_role := 'case_officer';
              ELSE
                actor_role := sla.staff_acts_as(ARRAY['supervisor']);
              END IF;
              IF actor_role IS NULL THEN
                RAISE EXCEPTION 'only the assigned officer or a supervisor adds evidence' USING ERRCODE = 'insufficient_privilege';
              END IF;

              IF c.state = 'closed' THEN
                RAISE EXCEPTION 'a closed case takes no new evidence' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;
              IF p_kind IS NULL OR p_kind NOT IN ('file', 'paper_scan') THEN
                RAISE EXCEPTION 'staff add a file or a paper scan' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF (SELECT count(*) FROM evidence.evidence_items e
                  WHERE e.case_id = c.id
                    AND EXISTS (SELECT 1 FROM evidence.custody_events k
                                WHERE k.evidence_id = e.id AND k.event = 'uploaded' AND k.actor_kind = 'staff'))
                 >= evidence.staff_file_cap() THEN
                RAISE EXCEPTION 'this case already holds the most files staff can add' USING ERRCODE = 'program_limit_exceeded';
              END IF;

              INSERT INTO evidence.evidence_items (case_id, kind, object_key, filename_enc, mime_type, size_bytes, sha256, key_id, wrapped_dek)
              VALUES (c.id, p_kind, p_object_key, p_filename_enc, p_mime_type, p_size_bytes, p_sha256, 'evidence-kek', p_wrapped_dek)
              RETURNING id INTO item;

              INSERT INTO evidence.custody_events (evidence_id, event, actor_kind, actor_staff_id) VALUES (item, 'uploaded', 'staff', staff);

              PERFORM audit.append('staff', staff, actor_role, 'evidence.uploaded', c.id, 'evidence.evidence_items:' || item::text,
                jsonb_build_object('kind', p_kind, 'mime_type', p_mime_type, 'size_bytes', p_size_bytes), p_source_ip);

              RETURN item;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION evidence.staff_add_evidence(uuid, text, text, text, text, bigint, bytea, text, inet) IS 'UploadEvidence (staff-console-map.md §3.2; #214, Q75): the assigned officer or a supervisor adds a file or paper scan to an open case they can see. It waits in quarantine for the scan.'",
            'REVOKE EXECUTE ON FUNCTION evidence.staff_add_evidence(uuid, text, text, text, text, bigint, bytea, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION evidence.staff_add_evidence(uuid, text, text, text, text, bigint, bytea, text, inet) TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION evidence.staff_add_evidence(uuid, text, text, text, text, bigint, bytea, text, inet)',
            'DROP FUNCTION evidence.staff_file_cap()',
        ]);
    }
};
