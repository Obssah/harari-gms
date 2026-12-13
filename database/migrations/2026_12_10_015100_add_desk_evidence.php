<?php

use App\Database\OwnerMigration;

/*
| The paper form's scan, added at the desk (screen C14 part d; issue #574;
| Q75, Q83, Q130, Q176). Module M6, Lane 1.
|
| - A new desk case has no officer, so evidence.staff_add_evidence refuses
|   the clerk, and the paper form handed in at the desk could not be put
|   on the case. intake.add_desk_evidence(...) lets the clerk who filed
|   the case, with an active account, add a paper_scan or a file within 30
|   minutes of filing, at most 10 of them, while the case is open.
| - The item takes the same path as any other: the object waits in
|   quarantine for the scan, and only a clean item can be opened. The
|   custody event "uploaded" names the clerk; the audit event
|   evidence.uploaded their role, with {"at": "desk"}. The files count
|   towards the 50 staff may add to a case (Q75).
| - The clerk cannot list or open the evidence afterwards: they do not see
|   the case once it is filed (Q83).
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            'CREATE FUNCTION intake.desk_file_cap() RETURNS integer LANGUAGE sql IMMUTABLE AS $$ SELECT 10 $$',
            "COMMENT ON FUNCTION intake.desk_file_cap() IS 'Q176: the most files the filing clerk may add to a case at the desk.'",

            <<<'SQL'
            CREATE FUNCTION intake.add_desk_evidence(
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
              a intake.assisted_intakes;
              c cases.cases;
              item uuid;
            BEGIN
              SELECT i.* INTO a FROM intake.assisted_intakes i JOIN access.staff_users s ON s.id = i.clerk_id
              WHERE i.case_id = p_case_id AND i.clerk_id = staff AND s.status = 'active'
                AND i.recorded_at > clock_timestamp() - interval '30 minutes';
              IF a.id IS NULL THEN
                RAISE EXCEPTION 'only the clerk who filed the case adds its scan, within 30 minutes' USING ERRCODE = 'insufficient_privilege';
              END IF;

              SELECT * INTO c FROM cases.cases WHERE id = p_case_id FOR UPDATE;
              IF c.state = 'closed' THEN
                RAISE EXCEPTION 'a closed case takes no new evidence' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;
              IF p_kind IS NULL OR p_kind NOT IN ('file', 'paper_scan') THEN
                RAISE EXCEPTION 'staff add a file or a paper scan' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF (SELECT count(*) FROM evidence.evidence_items e
                  WHERE e.case_id = c.id
                    AND EXISTS (SELECT 1 FROM evidence.custody_events k
                                WHERE k.evidence_id = e.id AND k.event = 'uploaded' AND k.actor_kind = 'staff' AND k.actor_staff_id = staff))
                 >= intake.desk_file_cap()
                 OR (SELECT count(*) FROM evidence.evidence_items e
                     WHERE e.case_id = c.id
                       AND EXISTS (SELECT 1 FROM evidence.custody_events k
                                   WHERE k.evidence_id = e.id AND k.event = 'uploaded' AND k.actor_kind = 'staff'))
                 >= evidence.staff_file_cap() THEN
                RAISE EXCEPTION 'this filing already holds the most files the desk can add' USING ERRCODE = 'program_limit_exceeded';
              END IF;

              INSERT INTO evidence.evidence_items (case_id, kind, object_key, filename_enc, mime_type, size_bytes, sha256, key_id, wrapped_dek)
              VALUES (c.id, p_kind, p_object_key, p_filename_enc, p_mime_type, p_size_bytes, p_sha256, 'evidence-kek', p_wrapped_dek)
              RETURNING id INTO item;

              INSERT INTO evidence.custody_events (evidence_id, event, actor_kind, actor_staff_id) VALUES (item, 'uploaded', 'staff', staff);

              PERFORM audit.append('staff', staff, a.clerk_role, 'evidence.uploaded', c.id, 'evidence.evidence_items:' || item::text,
                jsonb_build_object('kind', p_kind, 'mime_type', p_mime_type, 'size_bytes', p_size_bytes, 'at', 'desk'), p_source_ip);

              RETURN item;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION intake.add_desk_evidence(uuid, text, text, text, text, bigint, bytea, text, inet) IS 'C14 part d (#574; Q176): the filing clerk adds the paper form''s scan or a file to the case, within 30 minutes, at most 10. It waits in quarantine for the scan.'",
            'REVOKE EXECUTE ON FUNCTION intake.add_desk_evidence(uuid, text, text, text, text, bigint, bytea, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION intake.add_desk_evidence(uuid, text, text, text, text, bigint, bytea, text, inet) TO gms_staff',
            'REVOKE EXECUTE ON FUNCTION intake.desk_file_cap() FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION intake.desk_file_cap() TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION intake.add_desk_evidence(uuid, text, text, text, text, bigint, bytea, text, inet)',
            'DROP FUNCTION intake.desk_file_cap()',
        ]);
    }
};
