<?php

use App\Database\OwnerMigration;

/*
| The audit integrity page (issue #244; staff-console-map.md D17;
| data-model.md §8; Q90). Module M12, Lane 1.
|
| - audit.chain_checks: every check of the chain, kept. Append-only;
|   auditors and the DPO in force read it.
| - audit.record_chain_check(statement problems), for gms_worker (the
|   nightly job), and audit.check_chain_now(statement problems), for an
|   auditor or the DPO in force. Both run audit.verify() and
|   audit.verify_anchors() themselves, so the stored result of those
|   checks is the database's own. The caller adds only what the database
|   cannot see: the anchors whose signed statement fails, checked with
|   the anchor key outside it. Each check writes audit.chain_checked.
| - audit.integrity_status(), for an auditor or the DPO in force: the
|   chain's last event, the last check, the last anchor, the events
|   since it, and the year the partitions reach.
| - The nightly job reads audit.chain_anchors to check each statement's
|   signature; until now only reviewers had a policy on it, so as
|   gms_worker it saw no anchor. worker_read lets it read them.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            'CREATE POLICY worker_read ON audit.chain_anchors FOR SELECT TO gms_worker USING (true)',
            'GRANT SELECT ON audit.chain_anchors TO gms_worker',

            <<<'SQL'
            CREATE TABLE audit.chain_checks (
                id bigint PRIMARY KEY GENERATED ALWAYS AS IDENTITY,
                checked_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                checked_by uuid REFERENCES access.staff_users (id),
                up_to_event_id bigint NOT NULL CHECK (up_to_event_id >= 0),
                events_checked bigint NOT NULL CHECK (events_checked >= 0),
                first_bad_id bigint,
                problem text CHECK (problem IN ('missing', 'broken_link', 'altered', 'head_mismatch')),
                anchors integer NOT NULL CHECK (anchors >= 0),
                anchor_problems text[] NOT NULL DEFAULT '{}' CHECK (array_position(anchor_problems, NULL) IS NULL),
                sound boolean GENERATED ALWAYS AS (problem IS NULL AND cardinality(anchor_problems) = 0) STORED,
                CONSTRAINT chain_checks_problem_has_event CHECK ((problem IS NULL) = (first_bad_id IS NULL))
            )
            SQL,
            "COMMENT ON TABLE audit.chain_checks IS 'D17: each check of the audit chain and its anchors; checked_by is NULL for the nightly job (Q90).'",
            <<<'SQL'
            CREATE FUNCTION audit.refuse_check_change() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              RAISE EXCEPTION 'audit.chain_checks is append-only' USING ERRCODE = 'insufficient_privilege';
            END
            $$
            SQL,
            'CREATE TRIGGER append_only BEFORE UPDATE OR DELETE ON audit.chain_checks FOR EACH ROW EXECUTE FUNCTION audit.refuse_check_change()',
            'CREATE TRIGGER append_only_truncate BEFORE TRUNCATE ON audit.chain_checks FOR EACH STATEMENT EXECUTE FUNCTION audit.refuse_check_change()',
            'ALTER TABLE audit.chain_checks ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE audit.chain_checks FORCE ROW LEVEL SECURITY',
            'CREATE POLICY reviewers_read ON audit.chain_checks FOR SELECT TO gms_staff USING (audit.staff_reviews_audit())',
            'GRANT SELECT ON audit.chain_checks TO gms_staff',

            // Not granted: the two entry points below decide who may check.
            <<<'SQL'
            CREATE FUNCTION audit.store_chain_check(p_checked_by uuid, p_statement_problems text[])
            RETURNS audit.chain_checks
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              head bigint;
              chain record;
              found_problems text[];
              anchor_count integer;
              stored audit.chain_checks;
            BEGIN
              IF p_statement_problems IS NULL OR array_position(p_statement_problems, NULL) IS NOT NULL THEN
                RAISE EXCEPTION 'statement problems are a list of texts' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              SELECT h.last_id INTO STRICT head FROM audit.chain_head h WHERE h.singleton;
              SELECT * INTO STRICT chain FROM audit.verify();
              SELECT coalesce(array_agg(format('anchor %s (event %s): %s', v.anchor_id, v.up_to_event_id, v.problem) ORDER BY v.anchor_id), '{}')
                INTO found_problems
                FROM audit.verify_anchors() v;
              SELECT count(*) INTO anchor_count FROM audit.chain_anchors;

              INSERT INTO audit.chain_checks (checked_by, up_to_event_id, events_checked, first_bad_id, problem, anchors, anchor_problems)
              VALUES (p_checked_by, head, chain.checked, chain.first_bad_id, chain.problem, anchor_count, found_problems || p_statement_problems)
              RETURNING * INTO stored;

              PERFORM audit.append(
                CASE WHEN p_checked_by IS NULL THEN 'system' ELSE 'staff' END, p_checked_by, NULL,
                'audit.chain_checked', NULL, 'audit.chain_checks:' || stored.id::text,
                jsonb_build_object('up_to_event_id', head, 'sound', stored.sound), NULL);

              RETURN stored;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION audit.store_chain_check(uuid, text[]) FROM PUBLIC',

            <<<'SQL'
            CREATE FUNCTION audit.record_chain_check(p_statement_problems text[])
            RETURNS SETOF audit.chain_checks
            LANGUAGE sql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT * FROM audit.store_chain_check(NULL, p_statement_problems)
            $$
            SQL,
            "COMMENT ON FUNCTION audit.record_chain_check(text[]) IS 'D17: the nightly check, stored (Q90).'",
            'REVOKE EXECUTE ON FUNCTION audit.record_chain_check(text[]) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION audit.record_chain_check(text[]) TO gms_worker',

            <<<'SQL'
            CREATE FUNCTION audit.check_chain_now(p_statement_problems text[])
            RETURNS SETOF audit.chain_checks
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              staff uuid := access.current_staff_id();
            BEGIN
              IF staff IS NULL OR NOT audit.staff_reviews_audit() THEN
                RAISE EXCEPTION 'only an auditor or the DPO checks the chain' USING ERRCODE = 'insufficient_privilege';
              END IF;

              RETURN QUERY SELECT * FROM audit.store_chain_check(staff, p_statement_problems);
            END
            $$
            SQL,
            "COMMENT ON FUNCTION audit.check_chain_now(text[]) IS 'D17: a check on demand by an auditor or the DPO, stored (Q90).'",
            'REVOKE EXECUTE ON FUNCTION audit.check_chain_now(text[]) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION audit.check_chain_now(text[]) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION audit.integrity_status()
            RETURNS TABLE (last_event_id bigint, check_id bigint, checked_at timestamptz, checked_by uuid, check_up_to bigint,
                           sound boolean, problem text, first_bad_id bigint, anchor_problems text[],
                           anchor_id bigint, anchored_up_to bigint, anchored_at timestamptz, events_since_anchor bigint,
                           partitioned_through integer)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF NOT audit.staff_reviews_audit() THEN
                RAISE EXCEPTION 'only an auditor or the DPO reads the chain status' USING ERRCODE = 'insufficient_privilege';
              END IF;

              RETURN QUERY
              SELECT h.last_id, c.id, c.checked_at, c.checked_by, c.up_to_event_id,
                     c.sound, c.problem, c.first_bad_id, c.anchor_problems,
                     a.id, a.up_to_event_id, a.anchored_at, h.last_id - coalesce(a.up_to_event_id, 0),
                     audit.partitioned_through()
              FROM audit.chain_head h
              LEFT JOIN LATERAL (SELECT * FROM audit.chain_checks ORDER BY id DESC LIMIT 1) c ON true
              LEFT JOIN LATERAL (SELECT * FROM audit.chain_anchors ORDER BY id DESC LIMIT 1) a ON true
              WHERE h.singleton;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION audit.integrity_status() IS 'D17: the chain head, the last check and anchor, for an auditor or the DPO (Q90).'",
            'REVOKE EXECUTE ON FUNCTION audit.integrity_status() FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION audit.integrity_status() TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION audit.integrity_status()',
            'DROP FUNCTION audit.check_chain_now(text[])',
            'DROP FUNCTION audit.record_chain_check(text[])',
            'DROP FUNCTION audit.store_chain_check(uuid, text[])',
            'DROP TABLE audit.chain_checks',
            'DROP FUNCTION audit.refuse_check_change()',
            'REVOKE SELECT ON audit.chain_anchors FROM gms_worker',
            'DROP POLICY worker_read ON audit.chain_anchors',
        ]);
    }
};
