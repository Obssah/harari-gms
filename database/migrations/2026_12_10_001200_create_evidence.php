<?php

use App\Database\OwnerMigration;

/*
| Evidence records and the chain of custody (ADR-0006, ADR-0011;
| data-model.md §3.5; issue #70).
|
| - evidence.evidence_items describes one encrypted object: a random object
|   key, the P2-encrypted file name, the type, size and SHA-256 of the
|   plaintext, the scan status and the wrapped data key. The object store
|   holds only ciphertext. Destroying wrapped_dek destroys the evidence
|   (crypto-shredding, data-model.md §9).
| - evidence.custody_events is append-only. Every upload, scan, view and
|   download adds a row, and a download must point at the step-up grant it
|   spent.
| - Nobody writes these tables directly. citizen.add_evidence (the filer,
|   with a proof), evidence.record_scan (the worker) and
|   evidence.record_access (staff, on cases they can see) write the item,
|   its custody event and the audit event together.
| - Staff read items and custody under the case's RLS. Only clean items can
|   be opened.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE evidence.evidence_items (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                case_id uuid NOT NULL REFERENCES cases.cases (id),
                message_id uuid,
                kind text NOT NULL CHECK (kind IN ('file', 'voice_note', 'paper_scan')),
                object_key text NOT NULL UNIQUE CHECK (object_key ~ '^[0-9a-f]{64}$'),
                filename_enc text NOT NULL CHECK (filename_enc LIKE 'p2v1.%'),
                mime_type text NOT NULL CHECK (mime_type IN (
                    'image/jpeg', 'image/png', 'image/webp', 'image/heic', 'application/pdf',
                    'audio/mpeg', 'audio/mp4', 'audio/ogg', 'video/mp4',
                    'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')),
                size_bytes bigint NOT NULL CHECK (size_bytes BETWEEN 1 AND 104857600),
                sha256 bytea NOT NULL CHECK (length(sha256) = 32),
                scan_status text NOT NULL DEFAULT 'pending' CHECK (scan_status IN ('pending', 'clean', 'quarantined')),
                metadata_stripped boolean NOT NULL DEFAULT false,
                key_id text NOT NULL CHECK (key_id = 'evidence-kek'),
                wrapped_dek text NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now()
            )
            SQL,
            'CREATE INDEX evidence_items_case_id_idx ON evidence.evidence_items (case_id)',
            "COMMENT ON COLUMN evidence.evidence_items.wrapped_dek IS 'The object''s data key, wrapped by the key manager. Destroying it destroys the evidence (data-model.md §9).'",

            <<<'SQL'
            CREATE TABLE evidence.custody_events (
                id bigint PRIMARY KEY GENERATED ALWAYS AS IDENTITY,
                evidence_id uuid NOT NULL REFERENCES evidence.evidence_items (id),
                event text NOT NULL CHECK (event IN ('uploaded', 'scanned', 'viewed', 'downloaded', 'exported', 'shredded')),
                actor_kind text NOT NULL CHECK (actor_kind IN ('citizen', 'staff', 'system')),
                actor_staff_id uuid REFERENCES access.staff_users (id),
                reason text CHECK (reason ~ '^[a-z][a-z0-9_]*$'),
                step_up_grant_id uuid REFERENCES access.step_up_grants (id),
                occurred_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                CONSTRAINT custody_staff_named CHECK ((actor_kind = 'staff') = (actor_staff_id IS NOT NULL)),
                CONSTRAINT custody_download_needs_step_up CHECK (event <> 'downloaded' OR step_up_grant_id IS NOT NULL)
            )
            SQL,
            'CREATE INDEX custody_events_evidence_id_idx ON evidence.custody_events (evidence_id)',

            <<<'SQL'
            CREATE FUNCTION evidence.refuse_change() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              RAISE EXCEPTION 'evidence.custody_events is append-only' USING ERRCODE = 'insufficient_privilege';
            END
            $$
            SQL,
            'CREATE TRIGGER append_only BEFORE UPDATE OR DELETE ON evidence.custody_events FOR EACH ROW EXECUTE FUNCTION evidence.refuse_change()',
            'CREATE TRIGGER append_only_truncate BEFORE TRUNCATE ON evidence.custody_events FOR EACH STATEMENT EXECUTE FUNCTION evidence.refuse_change()',

            'ALTER TABLE evidence.evidence_items ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE evidence.evidence_items FORCE ROW LEVEL SECURITY',
            <<<'SQL'
            CREATE POLICY staff_read ON evidence.evidence_items FOR SELECT TO gms_staff
                USING (EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = evidence_items.case_id))
            SQL,
            'ALTER TABLE evidence.custody_events ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE evidence.custody_events FORCE ROW LEVEL SECURITY',
            <<<'SQL'
            CREATE POLICY staff_read ON evidence.custody_events FOR SELECT TO gms_staff
                USING (EXISTS (SELECT 1 FROM evidence.evidence_items e WHERE e.id = custody_events.evidence_id))
            SQL,
            'GRANT SELECT ON evidence.evidence_items, evidence.custody_events TO gms_staff',

            'CREATE FUNCTION evidence.citizen_file_cap() RETURNS integer LANGUAGE sql IMMUTABLE AS $$ SELECT 3 $$',
            "COMMENT ON FUNCTION evidence.citizen_file_cap() IS 'A12 (3 files), Q45: counted per case for now.'",

            // The filer adds evidence while the case is open.
            <<<'SQL'
            CREATE FUNCTION citizen.add_evidence(
                p_case_id uuid,
                p_proof text,
                p_kind text,
                p_object_key text,
                p_filename_enc text,
                p_mime_type text,
                p_size_bytes bigint,
                p_sha256 bytea,
                p_wrapped_dek text
            ) RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              item uuid;
              state text;
            BEGIN
              PERFORM citizen.require_proof(p_case_id, p_proof);

              SELECT c.state INTO state FROM cases.cases c WHERE c.id = p_case_id;
              IF state = 'closed' THEN
                RAISE EXCEPTION 'a closed case takes no new evidence' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              PERFORM 1 FROM cases.cases WHERE id = p_case_id FOR UPDATE;
              IF (SELECT count(*) FROM evidence.evidence_items e
                  WHERE e.case_id = p_case_id
                    AND EXISTS (SELECT 1 FROM evidence.custody_events k
                                WHERE k.evidence_id = e.id AND k.event = 'uploaded' AND k.actor_kind = 'citizen'))
                 >= evidence.citizen_file_cap() THEN
                RAISE EXCEPTION 'this case already holds the most files a citizen can add' USING ERRCODE = 'program_limit_exceeded';
              END IF;

              INSERT INTO evidence.evidence_items (case_id, kind, object_key, filename_enc, mime_type, size_bytes, sha256, key_id, wrapped_dek)
              VALUES (p_case_id, p_kind, p_object_key, p_filename_enc, p_mime_type, p_size_bytes, p_sha256, 'evidence-kek', p_wrapped_dek)
              RETURNING id INTO item;

              INSERT INTO evidence.custody_events (evidence_id, event, actor_kind) VALUES (item, 'uploaded', 'citizen');

              PERFORM audit.append('citizen', NULL, NULL, 'evidence.uploaded', p_case_id, 'evidence.evidence_items:' || item::text,
                jsonb_build_object('kind', p_kind, 'mime_type', p_mime_type, 'size_bytes', p_size_bytes), NULL);

              RETURN item;
            END
            $$
            SQL,
            'GRANT EXECUTE ON FUNCTION citizen.add_evidence(uuid, text, text, text, text, text, bigint, bytea, text) TO gms_citizen',

            // The scanner's verdict, once, on a pending item. Returns the
            // object key, so the worker can move a clean object out of
            // quarantine.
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

            // A member of staff opens a clean item on a case they can see.
            // A download spends a step-up grant for this case (ADR-0023).
            // Returns what is needed to fetch and decrypt the object.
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

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION evidence.record_access(uuid, text, text, inet)',
            'DROP FUNCTION evidence.record_scan(uuid, boolean, boolean)',
            'DROP FUNCTION citizen.add_evidence(uuid, text, text, text, text, text, bigint, bytea, text)',
            'DROP FUNCTION evidence.citizen_file_cap()',
            'DROP TABLE evidence.custody_events',
            'DROP FUNCTION evidence.refuse_change()',
            'DROP TABLE evidence.evidence_items',
        ]);
    }
};
