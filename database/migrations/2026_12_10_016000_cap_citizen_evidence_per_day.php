<?php

use App\Database\OwnerMigration;

/*
| A per-day quota on the files citizens add (issue #695; threat model
| TM-6.4; ADR-0011 step 1; Q193).
|
| - citizen.add_evidence kept 3 files per case (Q45) and 5 MB per file
|   (the application), but nothing across cases: a script filing cases
|   and adding files to each could fill the evidence store.
| - evidence.citizen_daily_bytes() is the quota: 2 GiB a day, Addis Ababa
|   day, for all citizen uploads together. Staff, desk and paper-scan
|   uploads do not count, and are not limited by it.
| - citizen.add_evidence refuses (53000, insufficient_resources) an
|   upload that would take the day past it. Uploads are summed one at a
|   time under an advisory lock, so two at once cannot both pass.
| - A partial index on the citizen "uploaded" custody events keeps the
|   sum to the day's rows.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            'CREATE FUNCTION evidence.citizen_daily_bytes() RETURNS bigint LANGUAGE sql IMMUTABLE AS $$ SELECT 2147483648::bigint $$',
            "COMMENT ON FUNCTION evidence.citizen_daily_bytes() IS 'TM-6.4, Q193: bytes all citizens may upload in an Addis Ababa day.'",
            'REVOKE ALL ON FUNCTION evidence.citizen_daily_bytes() FROM PUBLIC',
            "CREATE INDEX custody_events_citizen_uploads ON evidence.custody_events (occurred_at) WHERE event = 'uploaded' AND actor_kind = 'citizen'",

            <<<'SQL'
            CREATE OR REPLACE FUNCTION citizen.add_evidence(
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

              -- All citizens together take at most evidence.citizen_daily_bytes()
              -- a day (Addis Ababa day), so a flood of uploads cannot fill the
              -- store (threat model TM-6.4; Q193). One upload at a time sums it.
              PERFORM pg_advisory_xact_lock(hashtextextended('evidence.citizen_daily_bytes', 0));
              IF (SELECT coalesce(sum(e.size_bytes), 0)
                  FROM evidence.custody_events k
                  JOIN evidence.evidence_items e ON e.id = k.evidence_id
                  WHERE k.event = 'uploaded' AND k.actor_kind = 'citizen'
                    AND k.occurred_at >= date_trunc('day', clock_timestamp() AT TIME ZONE 'Africa/Addis_Ababa') AT TIME ZONE 'Africa/Addis_Ababa')
                 + p_size_bytes > evidence.citizen_daily_bytes() THEN
                RAISE EXCEPTION 'citizen files have reached today''s quota' USING ERRCODE = 'insufficient_resources';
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
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE OR REPLACE FUNCTION citizen.add_evidence(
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
            'DROP INDEX evidence.custody_events_citizen_uploads',
            'DROP FUNCTION evidence.citizen_daily_bytes()',
        ]);
    }
};
