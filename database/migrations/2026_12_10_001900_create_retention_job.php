<?php

use App\Database\OwnerMigration;

/*
| Retention and deletion (issue #84; data-model.md §9; DPIA §5).
|
| - config.retention_policies: how long a closed case is kept, then what.
|   Seeded with Q11's working value: 5 years after closure, then reduced
|   to a tombstone. ⚠ needs legal confirmation (LQ-16).
| - audit.retention_due(limit): closed cases past their period, not yet
|   reduced, and not on a legal hold (#82). For the worker.
| - audit.purge_case(case): re-checks all of that under a row lock, then:
|   1. deletes the vault entry (its data key goes with it);
|   2. crypto-shreds the evidence: the data keys and the file names are
|      destroyed, a "shredded" custody event is added, and the objects to
|      delete from storage are returned to the job;
|   3. deletes the questionnaire answers, the receipt links (and receipts
|      left with no case), the vault contacts and the unseal requests, and
|      clears the free text of the rating and the appeal;
|   4. reduces the case to a tombstone: reference, category, office,
|      state, closure reason and dates, and nothing about the citizen;
|   5. writes a deletion certificate (counts only, with its hash) and an
|      audit event.
| - audit.purge_expired_contacts(): vault contacts go 90 days after the
|   case closed (DPIA §5.1), unless it is on hold.
|
| Messages, notes, translations and AI suggestions get their own steps
| here when those tables exist.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            "CREATE FUNCTION audit.contact_retention() RETURNS interval LANGUAGE sql IMMUTABLE AS \$\$ SELECT interval '90 days' \$\$",
            "COMMENT ON FUNCTION audit.contact_retention() IS 'DPIA §5.1: vault contacts are deleted 90 days after the case closed. An appeal reopens it and restarts the count.'",

            <<<'SQL'
            CREATE TABLE config.retention_policies (
                retention_class text PRIMARY KEY CHECK (retention_class ~ '^[a-z][a-z0-9_]*$'),
                keep_for interval NOT NULL CHECK (keep_for > interval '0'),
                then_do text NOT NULL CHECK (then_do IN ('anonymise')),
                is_default boolean NOT NULL DEFAULT false
            )
            SQL,
            "COMMENT ON COLUMN config.retention_policies.then_do IS 'anonymise: the case becomes a tombstone (data-model.md §9). Deleting the row too waits for the tables that point at it.'",
            'CREATE UNIQUE INDEX retention_policies_one_default ON config.retention_policies (is_default) WHERE is_default',
            "INSERT INTO config.retention_policies (retention_class, keep_for, then_do, is_default) VALUES ('standard', interval '5 years', 'anonymise', true)",
            'ALTER TABLE config.retention_policies ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE config.retention_policies FORCE ROW LEVEL SECURITY',
            'CREATE POLICY read_all ON config.retention_policies FOR SELECT TO gms_staff, gms_worker USING (true)',
            'GRANT SELECT ON config.retention_policies TO gms_staff, gms_worker',

            'ALTER TABLE cases.cases ADD COLUMN tombstoned_at timestamptz',
            <<<'SQL'
            ALTER TABLE cases.cases ADD CONSTRAINT cases_tombstone_is_empty CHECK (
                tombstoned_at IS NULL OR (
                    filer_ref IS NULL AND description IS NULL AND incident_date IS NULL AND woreda_id IS NULL
                    AND kebele_id IS NULL AND map_point IS NULL AND notice_tag IS NULL AND flags = '{}'))
            SQL,

            'ALTER TABLE evidence.evidence_items ADD COLUMN shredded_at timestamptz',
            'ALTER TABLE evidence.evidence_items ALTER COLUMN wrapped_dek DROP NOT NULL',
            'ALTER TABLE evidence.evidence_items ALTER COLUMN filename_enc DROP NOT NULL',
            <<<'SQL'
            ALTER TABLE evidence.evidence_items ADD CONSTRAINT evidence_shredded_has_no_keys CHECK (
                (shredded_at IS NULL) = (wrapped_dek IS NOT NULL)
                AND (shredded_at IS NULL) = (filename_enc IS NOT NULL)
                AND (shredded_at IS NULL OR safe_object_key IS NULL))
            SQL,

            // A destroyed item is never opened again.
            <<<'SQL'
            CREATE FUNCTION evidence.refuse_shredded_access() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF NEW.event IN ('viewed', 'downloaded', 'exported')
                 AND EXISTS (SELECT 1 FROM evidence.evidence_items e WHERE e.id = NEW.evidence_id AND e.shredded_at IS NOT NULL) THEN
                RAISE EXCEPTION 'this evidence was destroyed under the retention schedule' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              RETURN NEW;
            END
            $$
            SQL,
            'CREATE TRIGGER refuse_shredded_access BEFORE INSERT ON evidence.custody_events FOR EACH ROW EXECUTE FUNCTION evidence.refuse_shredded_access()',

            <<<'SQL'
            CREATE TABLE audit.deletion_certificates (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                case_reference text NOT NULL UNIQUE,
                retention_class text NOT NULL,
                closed_month date NOT NULL CHECK (extract(day FROM closed_month) = 1),
                deleted_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                items jsonb NOT NULL CHECK (jsonb_typeof(items) = 'object'),
                hash bytea NOT NULL CHECK (octet_length(hash) = 32)
            )
            SQL,
            "COMMENT ON TABLE audit.deletion_certificates IS 'Proof of deletion without the content (data-model.md §9): counts only. hash = SHA-256 of the canonical text of the other fields.'",
            'CREATE TRIGGER append_only BEFORE UPDATE OR DELETE ON audit.deletion_certificates FOR EACH ROW EXECUTE FUNCTION audit.refuse_change()',
            'CREATE TRIGGER no_truncate BEFORE TRUNCATE ON audit.deletion_certificates FOR EACH STATEMENT EXECUTE FUNCTION audit.refuse_change()',
            'ALTER TABLE audit.deletion_certificates ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE audit.deletion_certificates FORCE ROW LEVEL SECURITY',
            'CREATE POLICY reviewers_read ON audit.deletion_certificates FOR SELECT TO gms_staff USING (audit.staff_reviews_audit())',
            'GRANT SELECT ON audit.deletion_certificates TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION audit.retention_due_check(c cases.cases) RETURNS boolean
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT c.state = 'closed' AND c.tombstoned_at IS NULL
                AND c.closed_at + (
                  SELECT p.keep_for FROM config.retention_policies p
                  WHERE p.retention_class = c.retention_class OR (c.retention_class IS NULL AND p.is_default)
                  ORDER BY p.is_default LIMIT 1) <= now()
                AND NOT audit.case_on_hold(c.id)
            $$
            SQL,

            <<<'SQL'
            CREATE FUNCTION audit.retention_due(p_limit integer)
            RETURNS SETOF uuid
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT c.id FROM cases.cases c
              WHERE c.state = 'closed' AND c.tombstoned_at IS NULL AND audit.retention_due_check(c)
              ORDER BY c.closed_at, c.id
              LIMIT least(greatest(p_limit, 1), 1000)
            $$
            SQL,
            'GRANT EXECUTE ON FUNCTION audit.retention_due(integer) TO gms_worker',

            <<<'SQL'
            CREATE FUNCTION audit.purge_case(p_case_id uuid)
            RETURNS TABLE (object_key text, area text)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases;
              class text;
              n_vault integer;
              n_contacts integer;
              n_evidence integer;
              n_answers integer;
              n_receipts integer;
              n_unseal integer;
              n_ratings integer;
              n_appeals integer;
              items jsonb;
              closed_month date;
              cert uuid;
              cert_hash bytea;
            BEGIN
              SELECT * INTO c FROM cases.cases WHERE id = p_case_id FOR UPDATE;
              IF c.id IS NULL THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'no_data_found';
              END IF;
              IF NOT audit.retention_due_check(c) THEN
                RAISE EXCEPTION 'this case is not due for deletion' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              class := coalesce(c.retention_class, (SELECT p.retention_class FROM config.retention_policies p WHERE p.is_default));

              -- 1. The vault, and the contacts and unseal records about it.
              DELETE FROM identity.vault_entries WHERE case_id = c.id;
              GET DIAGNOSTICS n_vault = ROW_COUNT;
              DELETE FROM identity.vault_contacts WHERE case_id = c.id;
              GET DIAGNOSTICS n_contacts = ROW_COUNT;
              DELETE FROM identity.unseal_approvals a USING identity.unseal_requests r WHERE a.request_id = r.id AND r.case_id = c.id;
              DELETE FROM identity.unseal_requests WHERE case_id = c.id;
              GET DIAGNOSTICS n_unseal = ROW_COUNT;

              -- 2. Crypto-shred the evidence; the job deletes the objects.
              RETURN QUERY
                SELECT e.object_key, CASE WHEN e.scan_status = 'clean' THEN 'evidence' ELSE 'quarantine' END
                FROM evidence.evidence_items e WHERE e.case_id = c.id AND e.shredded_at IS NULL
                UNION ALL
                SELECT e.safe_object_key, 'evidence'
                FROM evidence.evidence_items e WHERE e.case_id = c.id AND e.shredded_at IS NULL AND e.safe_object_key IS NOT NULL;

              UPDATE evidence.evidence_items
              SET wrapped_dek = NULL, filename_enc = NULL, shredded_at = clock_timestamp(),
                  safe_object_key = NULL, safe_mime_type = NULL, safe_size_bytes = NULL, safe_sha256 = NULL,
                  safe_wrapped_dek = NULL, metadata_stripped = false,
                  scan_status = CASE WHEN scan_status = 'pending' THEN 'quarantined' ELSE scan_status END,
                  scan_finding = CASE WHEN scan_status = 'pending' THEN 'GMS.Retention.Shredded' ELSE scan_finding END,
                  updated_at = clock_timestamp()
              WHERE case_id = c.id AND shredded_at IS NULL;
              GET DIAGNOSTICS n_evidence = ROW_COUNT;

              INSERT INTO evidence.custody_events (evidence_id, event, actor_kind, reason)
              SELECT e.id, 'shredded', 'system', 'retention'
              FROM evidence.evidence_items e WHERE e.case_id = c.id AND e.shredded_at IS NOT NULL
                AND NOT EXISTS (SELECT 1 FROM evidence.custody_events x WHERE x.evidence_id = e.id AND x.event = 'shredded');

              -- 3. Answers, receipts and free text.
              DELETE FROM cases.case_answers WHERE case_id = c.id;
              GET DIAGNOSTICS n_answers = ROW_COUNT;
              WITH links AS (DELETE FROM identity.receipt_cases WHERE case_id = c.id RETURNING receipt_id)
              DELETE FROM identity.receipts r
              WHERE r.id IN (SELECT receipt_id FROM links)
                AND NOT EXISTS (SELECT 1 FROM identity.receipt_cases rc WHERE rc.receipt_id = r.id AND rc.case_id <> c.id);
              GET DIAGNOSTICS n_receipts = ROW_COUNT;
              UPDATE cases.ratings SET comment = NULL, comment_language = NULL WHERE case_id = c.id AND comment IS NOT NULL;
              GET DIAGNOSTICS n_ratings = ROW_COUNT;
              UPDATE cases.appeals SET grounds = NULL, grounds_language = NULL, decision_reasons = NULL
              WHERE case_id = c.id AND (grounds IS NOT NULL OR decision_reasons IS NOT NULL);
              GET DIAGNOSTICS n_appeals = ROW_COUNT;

              -- 4. The tombstone.
              UPDATE cases.cases
              SET filer_ref = NULL, description = NULL, description_language = NULL, incident_date = NULL,
                  woreda_id = NULL, kebele_id = NULL, map_point = NULL, notice_tag = NULL, flags = '{}',
                  retention_class = class, tombstoned_at = clock_timestamp(), updated_at = clock_timestamp()
              WHERE id = c.id;

              -- 5. The certificate and the audit event.
              items := jsonb_build_object(
                'vault_entries', n_vault, 'vault_contacts', n_contacts, 'unseal_requests', n_unseal,
                'evidence_shredded', n_evidence, 'answers', n_answers, 'receipts', n_receipts,
                'rating_comments', n_ratings, 'appeal_texts', n_appeals);
              closed_month := date_trunc('month', c.closed_at AT TIME ZONE 'UTC')::date;
              cert := gen_random_uuid();
              cert_hash := sha256(convert_to(jsonb_build_object(
                'id', cert, 'case_reference', c.reference, 'retention_class', class,
                'closed_month', closed_month, 'items', items)::text, 'UTF8'));

              INSERT INTO audit.deletion_certificates (id, case_reference, retention_class, closed_month, items, hash)
              VALUES (cert, c.reference, class, closed_month, items, cert_hash);

              PERFORM audit.append('system', NULL, NULL, 'retention.case_deleted', c.id, 'audit.deletion_certificates:' || cert::text,
                jsonb_build_object('retention_class', class, 'hash', encode(cert_hash, 'hex')), NULL);
            END
            $$
            SQL,
            'GRANT EXECUTE ON FUNCTION audit.purge_case(uuid) TO gms_worker',

            <<<'SQL'
            CREATE FUNCTION audit.purge_expired_contacts()
            RETURNS integer
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c record;
              n integer;
              total integer := 0;
            BEGIN
              FOR c IN
                SELECT DISTINCT k.id FROM cases.cases k
                JOIN identity.vault_contacts v ON v.case_id = k.id
                WHERE k.state = 'closed' AND k.closed_at + audit.contact_retention() <= now()
                  AND NOT audit.case_on_hold(k.id)
                ORDER BY k.id
              LOOP
                DELETE FROM identity.vault_contacts WHERE case_id = c.id;
                GET DIAGNOSTICS n = ROW_COUNT;
                total := total + n;
                PERFORM audit.append('system', NULL, NULL, 'retention.contacts_deleted', c.id, NULL,
                  jsonb_build_object('count', n), NULL);
              END LOOP;

              RETURN total;
            END
            $$
            SQL,
            'GRANT EXECUTE ON FUNCTION audit.purge_expired_contacts() TO gms_worker',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION audit.contact_retention()',
            'DROP FUNCTION audit.purge_expired_contacts()',
            'DROP FUNCTION audit.purge_case(uuid)',
            'DROP FUNCTION audit.retention_due(integer)',
            'DROP FUNCTION audit.retention_due_check(cases.cases)',
            'DROP TABLE audit.deletion_certificates',
            'DROP TRIGGER refuse_shredded_access ON evidence.custody_events',
            'DROP FUNCTION evidence.refuse_shredded_access()',
            'ALTER TABLE evidence.evidence_items DROP CONSTRAINT evidence_shredded_has_no_keys',
            'ALTER TABLE evidence.evidence_items DROP COLUMN shredded_at',
            'ALTER TABLE evidence.evidence_items ALTER COLUMN filename_enc SET NOT NULL',
            'ALTER TABLE evidence.evidence_items ALTER COLUMN wrapped_dek SET NOT NULL',
            'ALTER TABLE cases.cases DROP CONSTRAINT cases_tombstone_is_empty',
            'ALTER TABLE cases.cases DROP COLUMN tombstoned_at',
            'DROP TABLE config.retention_policies',
        ]);
    }
};
