<?php

use App\Database\OwnerMigration;

/*
| The daily audit anchor (data-model.md §8; issue #76).
|
| audit.verify() catches a changed, removed or re-linked event, but not a
| chain that someone with owner rights rewrote whole, hashes included. The
| anchor catches that: each day the worker records the hash of the last
| event in audit.chain_anchors, signs it with the key manager's
| audit-anchor key, and exports the signed statement outside the database
| (with the backups, and to the DPO). An anchor that no longer matches its
| event, in the database or in an export, shows the rewrite.
|
| - audit.anchor_candidate() gives the worker the head and verifies the
|   chain since the last anchor.
| - audit.record_anchor() checks it all again and appends the anchor,
|   with the signature, and an audit.anchored event.
| - audit.verify_anchors() checks every anchor against its event.
| - audit.chain_anchors is append-only. Auditors and the DPO read it (D17).
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE audit.chain_anchors (
                id bigint PRIMARY KEY GENERATED ALWAYS AS IDENTITY,
                up_to_event_id bigint NOT NULL UNIQUE CHECK (up_to_event_id > 0),
                hash bytea NOT NULL CHECK (octet_length(hash) = 32),
                statement text NOT NULL,
                signature text NOT NULL CHECK (signature <> ''),
                anchored_at timestamptz NOT NULL DEFAULT clock_timestamp()
            )
            SQL,
            "COMMENT ON COLUMN audit.chain_anchors.statement IS 'The exact text that was signed: the canonical JSON of the anchor (App\\\\Audit\\\\AnchorStatement).'",
            <<<'SQL'
            CREATE FUNCTION audit.refuse_anchor_change() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              RAISE EXCEPTION 'audit.chain_anchors is append-only' USING ERRCODE = 'insufficient_privilege';
            END
            $$
            SQL,
            'CREATE TRIGGER append_only BEFORE UPDATE OR DELETE ON audit.chain_anchors FOR EACH ROW EXECUTE FUNCTION audit.refuse_anchor_change()',
            'CREATE TRIGGER append_only_truncate BEFORE TRUNCATE ON audit.chain_anchors FOR EACH STATEMENT EXECUTE FUNCTION audit.refuse_anchor_change()',
            'ALTER TABLE audit.chain_anchors ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE audit.chain_anchors FORCE ROW LEVEL SECURITY',
            'CREATE POLICY reviewers_read ON audit.chain_anchors FOR SELECT TO gms_staff USING (audit.staff_reviews_audit())',
            'GRANT SELECT ON audit.chain_anchors TO gms_staff',

            // What the next anchor would cover, and whether the chain since
            // the last anchor verifies. Nothing new: up_to_event_id is the
            // last anchor's.
            <<<'SQL'
            CREATE FUNCTION audit.anchor_candidate()
            RETURNS TABLE (up_to_event_id bigint, hash bytea, previous_anchor_id bigint, previous_up_to bigint, checked bigint, first_bad_id bigint, problem text)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              head record;
              last_anchor record;
              v record;
            BEGIN
              SELECT h.last_id, h.last_hash INTO STRICT head FROM audit.chain_head h WHERE h.singleton;
              SELECT a.id, a.up_to_event_id INTO last_anchor FROM audit.chain_anchors a ORDER BY a.id DESC LIMIT 1;
              SELECT * INTO v FROM audit.verify(coalesce(last_anchor.up_to_event_id, 0) + 1, head.last_id);

              RETURN QUERY SELECT head.last_id, head.last_hash, last_anchor.id, last_anchor.up_to_event_id, v.checked, v.first_bad_id, v.problem;
            END
            $$
            SQL,
            'GRANT EXECUTE ON FUNCTION audit.anchor_candidate() TO gms_worker',

            <<<'SQL'
            CREATE FUNCTION audit.record_anchor(p_up_to_event_id bigint, p_hash bytea, p_statement text, p_signature text)
            RETURNS bigint
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              last_up_to bigint;
              event_hash bytea;
              v record;
              anchor bigint;
            BEGIN
              LOCK TABLE audit.chain_anchors IN EXCLUSIVE MODE;
              SELECT max(a.up_to_event_id) INTO last_up_to FROM audit.chain_anchors a;
              IF p_up_to_event_id <= coalesce(last_up_to, 0) THEN
                RAISE EXCEPTION 'nothing new to anchor' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              SELECT e.hash INTO event_hash FROM audit.events e WHERE e.id = p_up_to_event_id;
              IF event_hash IS NULL OR event_hash IS DISTINCT FROM p_hash THEN
                RAISE EXCEPTION 'the hash is not that of event %', p_up_to_event_id USING ERRCODE = 'data_corrupted';
              END IF;

              SELECT * INTO v FROM audit.verify(coalesce(last_up_to, 0) + 1, p_up_to_event_id);
              IF v.problem IS NOT NULL THEN
                RAISE EXCEPTION 'the chain is broken at event % (%)', v.first_bad_id, v.problem USING ERRCODE = 'data_corrupted';
              END IF;

              IF p_statement NOT LIKE '%"up_to_event_id":' || p_up_to_event_id || ',%'
                 OR p_statement NOT LIKE '%"hash":"' || encode(p_hash, 'hex') || '"%' THEN
                RAISE EXCEPTION 'the statement does not name this event and hash' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              INSERT INTO audit.chain_anchors (up_to_event_id, hash, statement, signature)
              VALUES (p_up_to_event_id, p_hash, p_statement, p_signature)
              RETURNING id INTO anchor;

              PERFORM audit.append('system', NULL, NULL, 'audit.anchored', NULL, 'audit.chain_anchors:' || anchor::text,
                jsonb_build_object('up_to_event_id', p_up_to_event_id, 'hash', encode(p_hash, 'hex')), NULL);

              RETURN anchor;
            END
            $$
            SQL,
            'GRANT EXECUTE ON FUNCTION audit.record_anchor(bigint, bytea, text, text) TO gms_worker',

            // Anchors whose event is gone or has another hash.
            <<<'SQL'
            CREATE FUNCTION audit.verify_anchors()
            RETURNS TABLE (anchor_id bigint, up_to_event_id bigint, problem text)
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT a.id, a.up_to_event_id,
                     CASE WHEN e.id IS NULL THEN 'missing' ELSE 'hash_mismatch' END
              FROM audit.chain_anchors a
              LEFT JOIN audit.events e ON e.id = a.up_to_event_id
              WHERE e.id IS NULL OR e.hash IS DISTINCT FROM a.hash
              ORDER BY a.id
            $$
            SQL,
            'GRANT EXECUTE ON FUNCTION audit.verify_anchors() TO gms_staff, gms_worker',

            // One anchor, for checking an export against the database.
            <<<'SQL'
            CREATE FUNCTION audit.anchor(p_up_to_event_id bigint)
            RETURNS TABLE (id bigint, hash bytea, statement text, signature text, event_hash bytea)
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT a.id, a.hash, a.statement, a.signature, e.hash
              FROM audit.chain_anchors a
              LEFT JOIN audit.events e ON e.id = a.up_to_event_id
              WHERE a.up_to_event_id = p_up_to_event_id
            $$
            SQL,
            'GRANT EXECUTE ON FUNCTION audit.anchor(bigint) TO gms_worker',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION audit.anchor(bigint)',
            'DROP FUNCTION audit.verify_anchors()',
            'DROP FUNCTION audit.record_anchor(bigint, bytea, text, text)',
            'DROP FUNCTION audit.anchor_candidate()',
            'DROP TABLE audit.chain_anchors',
            'DROP FUNCTION audit.refuse_anchor_change()',
        ]);
    }
};
