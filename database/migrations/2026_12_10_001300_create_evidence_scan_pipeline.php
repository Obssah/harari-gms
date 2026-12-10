<?php

use App\Database\OwnerMigration;

/*
| The evidence scan pipeline for the MVP (ADR-0011 steps 3, 4 and 6;
| issue #72).
|
| - The worker fetches a pending item with evidence.scan_input, decrypts
|   it, scans it (ClamAV) and, for images, makes a safe copy re-encoded
|   without metadata (EXIF, GPS). The safe copy is encrypted under its own
|   data key and hashed, like the original.
| - evidence.record_scan now records the finding and the safe copy.
| - Staff view only a safe copy. The original opens only by download, which
|   spends a step-up grant (ADR-0011: "originals viewable only by download,
|   behind a warning"). Items without a safe copy (PDF, audio, video,
|   Office until CDR in v1.1) are download-only.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            ALTER TABLE evidence.evidence_items
                ADD COLUMN scan_finding text CHECK (char_length(scan_finding) BETWEEN 1 AND 200),
                ADD COLUMN safe_object_key text UNIQUE CHECK (safe_object_key ~ '^[0-9a-f]{64}$'),
                ADD COLUMN safe_mime_type text CHECK (safe_mime_type IN ('image/jpeg', 'image/png', 'image/webp')),
                ADD COLUMN safe_size_bytes bigint CHECK (safe_size_bytes BETWEEN 1 AND 104857600),
                ADD COLUMN safe_sha256 bytea CHECK (length(safe_sha256) = 32),
                ADD COLUMN safe_wrapped_dek text,
                ADD CONSTRAINT evidence_safe_copy_whole CHECK (
                    num_nulls(safe_object_key, safe_mime_type, safe_size_bytes, safe_sha256, safe_wrapped_dek) IN (0, 5)),
                ADD CONSTRAINT evidence_safe_copy_only_when_clean CHECK (safe_object_key IS NULL OR scan_status = 'clean'),
                ADD CONSTRAINT evidence_stripped_means_safe_copy CHECK (metadata_stripped = (safe_object_key IS NOT NULL)),
                ADD CONSTRAINT evidence_finding_only_when_quarantined CHECK (scan_finding IS NULL OR scan_status = 'quarantined')
            SQL,
            "COMMENT ON COLUMN evidence.evidence_items.safe_object_key IS 'ADR-0011 step 4: the image re-encoded without metadata. Staff view only this copy.'",

            // What the worker needs to scan a pending item.
            <<<'SQL'
            CREATE FUNCTION evidence.scan_input(p_evidence_id uuid)
            RETURNS TABLE (object_key text, wrapped_dek text, mime_type text, sha256 bytea)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              e evidence.evidence_items;
            BEGIN
              SELECT * INTO e FROM evidence.evidence_items WHERE id = p_evidence_id;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no such evidence' USING ERRCODE = 'no_data_found';
              END IF;
              IF e.scan_status <> 'pending' THEN
                RAISE EXCEPTION 'this item was already scanned' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              RETURN QUERY SELECT e.object_key, e.wrapped_dek, e.mime_type, e.sha256;
            END
            $$
            SQL,
            'GRANT EXECUTE ON FUNCTION evidence.scan_input(uuid) TO gms_worker',

            'DROP FUNCTION evidence.record_scan(uuid, boolean, boolean)',
            <<<'SQL'
            CREATE FUNCTION evidence.record_scan(
                p_evidence_id uuid,
                p_clean boolean,
                p_finding text,
                p_safe_object_key text,
                p_safe_mime_type text,
                p_safe_size_bytes bigint,
                p_safe_sha256 bytea,
                p_safe_wrapped_dek text
            ) RETURNS text
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              e evidence.evidence_items;
              result text;
            BEGIN
              SELECT * INTO e FROM evidence.evidence_items WHERE id = p_evidence_id FOR UPDATE;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no such evidence' USING ERRCODE = 'no_data_found';
              END IF;
              IF e.scan_status <> 'pending' THEN
                RAISE EXCEPTION 'this item was already scanned' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;
              IF p_clean AND p_finding IS NOT NULL THEN
                RAISE EXCEPTION 'a clean item has no finding' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF NOT p_clean AND (p_finding IS NULL OR p_safe_object_key IS NOT NULL) THEN
                RAISE EXCEPTION 'a quarantined item has a finding and no safe copy' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              result := CASE WHEN NOT p_clean THEN 'quarantined'
                             WHEN p_safe_object_key IS NOT NULL THEN 'clean_safe_copy'
                             ELSE 'clean' END;

              UPDATE evidence.evidence_items
              SET scan_status = CASE WHEN p_clean THEN 'clean' ELSE 'quarantined' END,
                  scan_finding = p_finding,
                  safe_object_key = p_safe_object_key,
                  safe_mime_type = p_safe_mime_type,
                  safe_size_bytes = p_safe_size_bytes,
                  safe_sha256 = p_safe_sha256,
                  safe_wrapped_dek = p_safe_wrapped_dek,
                  metadata_stripped = p_safe_object_key IS NOT NULL,
                  updated_at = clock_timestamp()
              WHERE id = e.id;

              INSERT INTO evidence.custody_events (evidence_id, event, actor_kind, reason)
              VALUES (e.id, 'scanned', 'system', result);

              PERFORM audit.append('system', NULL, NULL, 'evidence.scanned', e.case_id, 'evidence.evidence_items:' || e.id::text,
                jsonb_strip_nulls(jsonb_build_object('result', result, 'finding', p_finding)), NULL);

              RETURN e.object_key;
            END
            $$
            SQL,
            'GRANT EXECUTE ON FUNCTION evidence.record_scan(uuid, boolean, text, text, text, bigint, bytea, text) TO gms_worker',

            // A view opens the safe copy; a download opens the original and
            // spends a step-up grant for the case.
            'DROP FUNCTION evidence.record_access(uuid, text, text, inet)',
            <<<'SQL'
            CREATE FUNCTION evidence.record_access(p_evidence_id uuid, p_event text, p_reason text, p_source_ip inet)
            RETURNS TABLE (copy text, object_key text, wrapped_dek text, filename_enc text, mime_type text, sha256 bytea)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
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
              END IF;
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
            $$
            SQL,
            'GRANT EXECUTE ON FUNCTION evidence.record_access(uuid, text, text, inet) TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        // Back to the functions of 2026_12_10_001200_create_evidence.
        $this->run([
            'DROP FUNCTION evidence.record_access(uuid, text, text, inet)',
            'DROP FUNCTION evidence.record_scan(uuid, boolean, text, text, text, bigint, bytea, text)',
            'DROP FUNCTION evidence.scan_input(uuid)',
            <<<'SQL'
            ALTER TABLE evidence.evidence_items
                DROP CONSTRAINT evidence_safe_copy_whole,
                DROP CONSTRAINT evidence_safe_copy_only_when_clean,
                DROP CONSTRAINT evidence_stripped_means_safe_copy,
                DROP CONSTRAINT evidence_finding_only_when_quarantined,
                DROP COLUMN scan_finding,
                DROP COLUMN safe_object_key,
                DROP COLUMN safe_mime_type,
                DROP COLUMN safe_size_bytes,
                DROP COLUMN safe_sha256,
                DROP COLUMN safe_wrapped_dek
            SQL,
            <<<'SQL'
            CREATE FUNCTION evidence.record_scan(p_evidence_id uuid, p_clean boolean, p_metadata_stripped boolean)
            RETURNS text
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              e evidence.evidence_items;
            BEGIN
              SELECT * INTO e FROM evidence.evidence_items WHERE id = p_evidence_id FOR UPDATE;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no such evidence' USING ERRCODE = 'no_data_found';
              END IF;
              IF e.scan_status <> 'pending' THEN
                RAISE EXCEPTION 'this item was already scanned' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              UPDATE evidence.evidence_items
              SET scan_status = CASE WHEN p_clean THEN 'clean' ELSE 'quarantined' END,
                  metadata_stripped = p_clean AND p_metadata_stripped,
                  updated_at = clock_timestamp()
              WHERE id = e.id;

              INSERT INTO evidence.custody_events (evidence_id, event, actor_kind, reason)
              VALUES (e.id, 'scanned', 'system', CASE WHEN p_clean THEN 'clean' ELSE 'quarantined' END);

              PERFORM audit.append('system', NULL, NULL, 'evidence.scanned', e.case_id, 'evidence.evidence_items:' || e.id::text,
                jsonb_build_object('result', CASE WHEN p_clean THEN 'clean' ELSE 'quarantined' END), NULL);

              RETURN e.object_key;
            END
            $$
            SQL,
            'GRANT EXECUTE ON FUNCTION evidence.record_scan(uuid, boolean, boolean) TO gms_worker',

            <<<'SQL'
            CREATE FUNCTION evidence.record_access(p_evidence_id uuid, p_event text, p_reason text, p_source_ip inet)
            RETURNS TABLE (object_key text, wrapped_dek text, filename_enc text, mime_type text, sha256 bytea)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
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
              END IF;
              IF e.scan_status <> 'clean' THEN
                RAISE EXCEPTION 'only a clean item can be opened' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              IF p_event = 'downloaded' THEN
                grant_id := access.use_step_up('evidence.download', e.case_id);
              END IF;

              INSERT INTO evidence.custody_events (evidence_id, event, actor_kind, actor_staff_id, reason, step_up_grant_id)
              VALUES (e.id, p_event, 'staff', staff, p_reason, grant_id);

              PERFORM audit.append('staff', staff, NULL, 'evidence.' || p_event, e.case_id, 'evidence.evidence_items:' || e.id::text,
                jsonb_strip_nulls(jsonb_build_object('reason', p_reason, 'step_up_grant_id', grant_id::text)), p_source_ip);

              RETURN QUERY SELECT e.object_key, e.wrapped_dek, e.filename_enc, e.mime_type, e.sha256;
            END
            $$
            SQL,
            'GRANT EXECUTE ON FUNCTION evidence.record_access(uuid, text, text, inet) TO gms_staff',
        ]);
    }
};
