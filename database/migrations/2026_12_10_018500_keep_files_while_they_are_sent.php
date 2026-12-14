<?php

use App\Database\OwnerMigration;

/*
| A file the filer sends in parts, so a dropped connection loses only the
| part on its way (screen A12; ADR-0021 "resumable (tus)"; issue #926;
| Q269). Both citizen servers see the same parts, so they are kept here
| and not on either server's disk.
|
| - evidence.partial_uploads: one file on its way to one case, tied to the
|   proof that started it (its SHA-256, never the proof), with its length
|   and how much has arrived. It lives for as long as a proof does
|   (evidence.partial_upload_lifetime(), 15 minutes).
| - evidence.partial_upload_parts: the parts, each sealed by the app
|   (FieldCipher, bound to the upload and the part's place) before it
|   reaches the database. The bytes are never here in the clear.
| - citizen.start_upload(case, proof, name, length): with the case's
|   proof, while the case takes files and holds fewer than its cap. Drops
|   every upload past its lifetime, and keeps at most three per proof (the
|   newest), so an abandoned file does not stay.
| - citizen.upload_received(upload, case, proof): its length and how much
|   has arrived.
| - citizen.add_upload_part(upload, case, proof, at, size, sealed): only
|   at the place the upload has reached, and never past its length.
| - citizen.take_upload(upload, case, proof): once every byte is in, the
|   name and the sealed parts in order; the upload is deleted with it.
|   citizen.add_evidence still decides whether the file is taken.
|
| A wrong proof, another proof's upload, an upload past its lifetime and an
| unknown one are all no_data_found.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            "CREATE FUNCTION evidence.partial_upload_lifetime() RETURNS interval LANGUAGE sql IMMUTABLE AS \$\$ SELECT interval '15 minutes' \$\$",
            "COMMENT ON FUNCTION evidence.partial_upload_lifetime() IS 'A12 (Q269): a file sent in parts is kept as long as the receipt proof that started it.'",
            'REVOKE EXECUTE ON FUNCTION evidence.partial_upload_lifetime() FROM PUBLIC',

            <<<'SQL'
            CREATE TABLE evidence.partial_uploads (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                case_id uuid NOT NULL REFERENCES cases.cases (id) ON DELETE CASCADE,
                proof_sha256 bytea NOT NULL CHECK (octet_length(proof_sha256) = 32),
                filename_enc text NOT NULL,
                length integer NOT NULL CHECK (length BETWEEN 1 AND 5242880),
                received integer NOT NULL DEFAULT 0,
                started_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                CONSTRAINT partial_uploads_received CHECK (received BETWEEN 0 AND length)
            )
            SQL,
            "COMMENT ON TABLE evidence.partial_uploads IS 'A12: a file the filer sends in parts, for at most evidence.partial_upload_lifetime() (ADR-0021; Q269).'",
            'CREATE INDEX partial_uploads_proof_idx ON evidence.partial_uploads (proof_sha256, started_at)',
            'CREATE INDEX partial_uploads_started_at_idx ON evidence.partial_uploads (started_at)',
            'CREATE INDEX partial_uploads_case_id_idx ON evidence.partial_uploads (case_id)',
            'ALTER TABLE evidence.partial_uploads ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE evidence.partial_uploads FORCE ROW LEVEL SECURITY',

            <<<'SQL'
            CREATE TABLE evidence.partial_upload_parts (
                upload_id uuid NOT NULL REFERENCES evidence.partial_uploads (id) ON DELETE CASCADE,
                starts_at integer NOT NULL CHECK (starts_at >= 0),
                size integer NOT NULL CHECK (size BETWEEN 1 AND 1048576),
                sealed text NOT NULL,
                PRIMARY KEY (upload_id, starts_at)
            )
            SQL,
            "COMMENT ON TABLE evidence.partial_upload_parts IS 'A12: the parts of a file on its way, each sealed by the app before it is stored (Q269).'",
            'ALTER TABLE evidence.partial_upload_parts ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE evidence.partial_upload_parts FORCE ROW LEVEL SECURITY',

            <<<'SQL'
            CREATE FUNCTION citizen.start_upload(p_case_id uuid, p_proof text, p_filename_enc text, p_length integer)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              owner bytea;
              made uuid;
            BEGIN
              PERFORM citizen.require_proof(p_case_id, p_proof);
              owner := sha256(convert_to(p_proof, 'UTF8'));

              IF (SELECT c.state FROM cases.cases c WHERE c.id = p_case_id) = 'closed' THEN
                RAISE EXCEPTION 'a closed case takes no new evidence' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;
              IF (SELECT count(*) FROM evidence.evidence_items e
                  WHERE e.case_id = p_case_id
                    AND EXISTS (SELECT 1 FROM evidence.custody_events k
                                WHERE k.evidence_id = e.id AND k.event = 'uploaded' AND k.actor_kind = 'citizen'))
                 >= evidence.citizen_file_cap() THEN
                RAISE EXCEPTION 'this case already holds the most files a citizen may add' USING ERRCODE = 'program_limit_exceeded';
              END IF;
              IF p_length IS NULL OR p_length NOT BETWEEN 1 AND 5242880 THEN
                RAISE EXCEPTION 'a file is 1 byte to 5 MB' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF p_filename_enc IS NULL OR p_filename_enc = '' THEN
                RAISE EXCEPTION 'a file needs its name' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              DELETE FROM evidence.partial_uploads u
              WHERE u.started_at < clock_timestamp() - evidence.partial_upload_lifetime();
              DELETE FROM evidence.partial_uploads u
              WHERE u.id IN (SELECT o.id FROM evidence.partial_uploads o
                             WHERE o.proof_sha256 = owner
                             ORDER BY o.started_at DESC OFFSET 2);

              INSERT INTO evidence.partial_uploads (case_id, proof_sha256, filename_enc, length)
              VALUES (p_case_id, owner, p_filename_enc, p_length)
              RETURNING id INTO made;

              RETURN made;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION citizen.start_upload(uuid, text, text, integer) IS 'A12: the filer starts sending a file in parts, with the case proof (ADR-0021; Q269).'",
            'REVOKE EXECUTE ON FUNCTION citizen.start_upload(uuid, text, text, integer) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.start_upload(uuid, text, text, integer) TO gms_citizen',

            // The one upload this proof started for this case, still in its lifetime; locked when asked.
            <<<'SQL'
            CREATE FUNCTION citizen.own_upload(p_upload uuid, p_case_id uuid, p_proof text, p_lock boolean)
            RETURNS evidence.partial_uploads
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              u evidence.partial_uploads;
            BEGIN
              PERFORM citizen.require_proof(p_case_id, p_proof);
              IF p_lock THEN
                SELECT * INTO u FROM evidence.partial_uploads o WHERE o.id = p_upload FOR UPDATE;
              ELSE
                SELECT * INTO u FROM evidence.partial_uploads o WHERE o.id = p_upload;
              END IF;
              IF NOT FOUND
                 OR u.case_id <> p_case_id
                 OR u.proof_sha256 <> sha256(convert_to(p_proof, 'UTF8'))
                 OR u.started_at < clock_timestamp() - evidence.partial_upload_lifetime() THEN
                RAISE EXCEPTION 'no such upload' USING ERRCODE = 'no_data_found';
              END IF;

              RETURN u;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.own_upload(uuid, uuid, text, boolean) FROM PUBLIC',

            <<<'SQL'
            CREATE FUNCTION citizen.upload_received(p_upload uuid, p_case_id uuid, p_proof text)
            RETURNS TABLE (length integer, received integer)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              u evidence.partial_uploads := citizen.own_upload(p_upload, p_case_id, p_proof, false);
            BEGIN
              RETURN QUERY SELECT u.length, u.received;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION citizen.upload_received(uuid, uuid, text) IS 'A12: how much of a file sent in parts has arrived (Q269).'",
            'REVOKE EXECUTE ON FUNCTION citizen.upload_received(uuid, uuid, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.upload_received(uuid, uuid, text) TO gms_citizen',

            <<<'SQL'
            CREATE FUNCTION citizen.add_upload_part(p_upload uuid, p_case_id uuid, p_proof text, p_at integer, p_size integer, p_sealed text)
            RETURNS integer
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              u evidence.partial_uploads := citizen.own_upload(p_upload, p_case_id, p_proof, true);
            BEGIN
              IF p_at IS DISTINCT FROM u.received THEN
                RAISE EXCEPTION 'the upload has reached another place' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;
              IF p_size IS NULL OR p_size < 1 OR p_size > 1048576 OR u.received + p_size > u.length
                 OR p_sealed IS NULL OR p_sealed = '' THEN
                RAISE EXCEPTION 'a part is 1 byte to 1 MB and ends within the file' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              INSERT INTO evidence.partial_upload_parts (upload_id, starts_at, size, sealed)
              VALUES (u.id, p_at, p_size, p_sealed);
              UPDATE evidence.partial_uploads o SET received = u.received + p_size WHERE o.id = u.id;

              RETURN u.received + p_size;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION citizen.add_upload_part(uuid, uuid, text, integer, integer, text) IS 'A12: the next sealed part of a file sent in parts, only where the upload has reached (Q269).'",
            'REVOKE EXECUTE ON FUNCTION citizen.add_upload_part(uuid, uuid, text, integer, integer, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.add_upload_part(uuid, uuid, text, integer, integer, text) TO gms_citizen',

            <<<'SQL'
            CREATE FUNCTION citizen.take_upload(p_upload uuid, p_case_id uuid, p_proof text)
            RETURNS TABLE (filename_enc text, parts text[])
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              u evidence.partial_uploads := citizen.own_upload(p_upload, p_case_id, p_proof, true);
              sealed text[];
            BEGIN
              IF u.received <> u.length THEN
                RAISE EXCEPTION 'the file has not all arrived' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              SELECT array_agg(p.sealed ORDER BY p.starts_at) INTO sealed
              FROM evidence.partial_upload_parts p WHERE p.upload_id = u.id;
              DELETE FROM evidence.partial_uploads o WHERE o.id = u.id;

              RETURN QUERY SELECT u.filename_enc, sealed;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION citizen.take_upload(uuid, uuid, text) IS 'A12: a file sent in parts, whole, once; the upload is deleted with it (Q269).'",
            'REVOKE EXECUTE ON FUNCTION citizen.take_upload(uuid, uuid, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.take_upload(uuid, uuid, text) TO gms_citizen',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION citizen.take_upload(uuid, uuid, text)',
            'DROP FUNCTION citizen.add_upload_part(uuid, uuid, text, integer, integer, text)',
            'DROP FUNCTION citizen.upload_received(uuid, uuid, text)',
            'DROP FUNCTION citizen.own_upload(uuid, uuid, text, boolean)',
            'DROP FUNCTION citizen.start_upload(uuid, text, text, integer)',
            'DROP TABLE evidence.partial_upload_parts',
            'DROP TABLE evidence.partial_uploads',
            'DROP FUNCTION evidence.partial_upload_lifetime()',
        ]);
    }
};
