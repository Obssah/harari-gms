<?php

use App\Database\OwnerMigration;

/*
| The audit chain (data-model.md §8; architecture.md §4.1 rule 3; ADR-0001).
|
| - audit.events is append-only and hash-chained. Each row's hash is
|   SHA-256(prev_hash || canonical form of the row), the canonical form being
|   the jsonb text of the row's fields (see audit.digest below).
| - The one way in: a runtime role takes the gms_audit role with SET LOCAL
|   ROLE inside the transaction of the change, and calls audit.append(). The
|   writer chooses none of id, time, prev_hash or hash: a trigger sets them
|   under a row lock on audit.chain_head, so the chain has exactly one order,
|   ids have no gaps, and a rolled-back change rolls back its event too.
| - audit.verify() recomputes the chain and finds a changed, removed or
|   re-linked row.
| - Staff read events under row-level security: a case's events only when
|   they can see the case (so the exclusion set applies), other events when
|   they are an auditor or the DPO, and always their own.
| - Only staff events may carry an IP address (ADR-0023; data-model.md §10).
|
| Partitioned by year on occurred_at. This migration creates 2026 to 2036; a
| scheduled job will add the years after (Lane 1 follow-up, #56). With no
| partition for the current year, every audited change fails: fail closed.
*/

return new class extends OwnerMigration
{
    private const FIRST_YEAR = 2026;

    private const LAST_YEAR = 2036;

    public function up(): void
    {
        $this->asOwner();

        $this->run([
            // Workers verify the chain and write events (as gms_audit).
            'GRANT USAGE ON SCHEMA audit TO gms_worker',

            <<<'SQL'
            CREATE FUNCTION audit.genesis_hash() RETURNS bytea
            LANGUAGE sql IMMUTABLE
            SET search_path = pg_catalog, pg_temp
            AS $$ SELECT decode(repeat('00', 32), 'hex') $$
            SQL,

            <<<'SQL'
            CREATE TABLE audit.chain_head (
                singleton boolean PRIMARY KEY DEFAULT true CHECK (singleton),
                last_id bigint NOT NULL CHECK (last_id >= 0),
                last_hash bytea NOT NULL CHECK (octet_length(last_hash) = 32)
            )
            SQL,
            "COMMENT ON TABLE audit.chain_head IS 'The last event of the chain. Locked and moved by the audit.chain trigger only; no runtime role has a grant on it.'",
            'INSERT INTO audit.chain_head (last_id, last_hash) VALUES (0, audit.genesis_hash())',
            'ALTER TABLE audit.chain_head ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE audit.chain_head FORCE ROW LEVEL SECURITY',

            <<<'SQL'
            CREATE TABLE audit.events (
                id bigint NOT NULL,
                occurred_at timestamptz NOT NULL DEFAULT now(),
                actor_kind text NOT NULL CHECK (actor_kind IN ('citizen', 'staff', 'system')),
                actor_ref uuid,
                actor_role text CHECK (actor_role ~ '^[a-z][a-z0-9_]*$'),
                action text NOT NULL CHECK (action ~ '^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$'),
                case_id uuid,
                subject text CHECK (subject ~ '^[a-z][a-z0-9_.]*:[A-Za-z0-9_-]+$' AND char_length(subject) <= 200),
                data jsonb NOT NULL DEFAULT '{}' CHECK (jsonb_typeof(data) = 'object'),
                source_ip inet,
                prev_hash bytea NOT NULL CHECK (octet_length(prev_hash) = 32),
                hash bytea NOT NULL CHECK (octet_length(hash) = 32),
                CONSTRAINT events_source_ip_staff_only CHECK (actor_kind = 'staff' OR source_ip IS NULL),
                CONSTRAINT events_source_ip_is_a_host CHECK (
                    source_ip IS NULL OR masklen(source_ip) = CASE family(source_ip) WHEN 4 THEN 32 ELSE 128 END),
                CONSTRAINT events_citizen_has_no_ref CHECK (actor_kind <> 'citizen' OR actor_ref IS NULL),
                CONSTRAINT events_staff_has_ref CHECK (actor_kind <> 'staff' OR actor_ref IS NOT NULL),
                PRIMARY KEY (id, occurred_at)
            ) PARTITION BY RANGE (occurred_at)
            SQL,
            "COMMENT ON TABLE audit.events IS 'Append-only, hash-chained (data-model.md §8). Holds codes and ids, never citizen text, identity or contact data. source_ip only for staff events (ADR-0023).'",
            "COMMENT ON COLUMN audit.events.actor_ref IS 'staff_user_id for staff, the system actor for system events, NULL for citizens (never an identity).'",
            "COMMENT ON COLUMN audit.events.source_ip IS 'The only IP address column in the database: staff sign-in and step-up only (data-model.md §10).'",
            'CREATE INDEX events_case_id_idx ON audit.events (case_id) WHERE case_id IS NOT NULL',
            'CREATE INDEX events_actor_ref_idx ON audit.events (actor_ref) WHERE actor_ref IS NOT NULL',
        ]);

        foreach (range(self::FIRST_YEAR, self::LAST_YEAR) as $year) {
            $next = $year + 1;
            $this->run([
                "CREATE TABLE audit.events_y{$year} PARTITION OF audit.events FOR VALUES FROM ('{$year}-01-01 00:00:00+00') TO ('{$next}-01-01 00:00:00+00')",
                // Read through audit.events only. A partition named directly
                // would skip the parent's policies, so it gets no grant and
                // no policy: nothing but the owner reads it.
                "ALTER TABLE audit.events_y{$year} ENABLE ROW LEVEL SECURITY",
                "ALTER TABLE audit.events_y{$year} FORCE ROW LEVEL SECURITY",
            ]);
        }

        $this->run([
            // The canonical form, documented for anyone who verifies an export
            // outside the database: the jsonb text of these ten fields (jsonb
            // sorts keys by length, then bytewise, and writes ", " and ": "),
            // with the time in UTC to the microsecond and the IP without a mask.
            <<<'SQL'
            CREATE FUNCTION audit.digest(
                p_prev_hash bytea,
                p_id bigint,
                p_occurred_at timestamptz,
                p_actor_kind text,
                p_actor_ref uuid,
                p_actor_role text,
                p_action text,
                p_case_id uuid,
                p_subject text,
                p_data jsonb,
                p_source_ip inet
            ) RETURNS bytea
            LANGUAGE sql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT sha256(p_prev_hash || convert_to(jsonb_build_object(
                'id', p_id,
                'occurred_at', to_char(p_occurred_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"'),
                'actor_kind', p_actor_kind,
                'actor_ref', p_actor_ref,
                'actor_role', p_actor_role,
                'action', p_action,
                'case_id', p_case_id,
                'subject', p_subject,
                'data', p_data,
                'source_ip', host(p_source_ip)
              )::text, 'UTF8'))
            $$
            SQL,

            // SECURITY DEFINER: the writer has no right on chain_head. FOR
            // UPDATE holds the head until the transaction ends, so ids follow
            // commit order. Under REPEATABLE READ a concurrent append raises a
            // serialization error instead of forking the chain.
            <<<'SQL'
            CREATE FUNCTION audit.chain() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              head record;
            BEGIN
              IF NEW.occurred_at IS DISTINCT FROM now() THEN
                RAISE EXCEPTION 'audit events take the time of their transaction'
                  USING ERRCODE = 'check_violation';
              END IF;

              SELECT h.last_id, h.last_hash INTO STRICT head
              FROM audit.chain_head h WHERE h.singleton FOR UPDATE;

              NEW.id := head.last_id + 1;
              NEW.prev_hash := head.last_hash;
              NEW.hash := audit.digest(NEW.prev_hash, NEW.id, NEW.occurred_at, NEW.actor_kind,
                NEW.actor_ref, NEW.actor_role, NEW.action, NEW.case_id, NEW.subject, NEW.data, NEW.source_ip);

              UPDATE audit.chain_head SET last_id = NEW.id, last_hash = NEW.hash WHERE singleton;

              RETURN NEW;
            END
            $$
            SQL,
            'CREATE TRIGGER events_chain BEFORE INSERT ON audit.events FOR EACH ROW EXECUTE FUNCTION audit.chain()',

            <<<'SQL'
            CREATE FUNCTION audit.refuse_change() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              RAISE EXCEPTION 'audit.events is append-only (data-model.md §8)'
                USING ERRCODE = 'insufficient_privilege';
            END
            $$
            SQL,
            'CREATE TRIGGER events_append_only BEFORE UPDATE OR DELETE ON audit.events FOR EACH ROW EXECUTE FUNCTION audit.refuse_change()',
            'CREATE TRIGGER events_no_truncate BEFORE TRUNCATE ON audit.events FOR EACH STATEMENT EXECUTE FUNCTION audit.refuse_change()',
            'CREATE TRIGGER chain_head_no_delete BEFORE DELETE ON audit.chain_head FOR EACH ROW EXECUTE FUNCTION audit.refuse_change()',
            'CREATE TRIGGER chain_head_no_truncate BEFORE TRUNCATE ON audit.chain_head FOR EACH STATEMENT EXECUTE FUNCTION audit.refuse_change()',
        ]);

        foreach (range(self::FIRST_YEAR, self::LAST_YEAR) as $year) {
            // Statement triggers are not inherited by partitions.
            $this->run([
                "CREATE TRIGGER events_no_truncate BEFORE TRUNCATE ON audit.events_y{$year} FOR EACH STATEMENT EXECUTE FUNCTION audit.refuse_change()",
            ]);
        }

        $this->run([
            // The writer's one statement. SECURITY INVOKER: it runs with the
            // rights of gms_audit, which may insert these columns and no more.
            <<<'SQL'
            CREATE FUNCTION audit.append(
                p_actor_kind text,
                p_actor_ref uuid,
                p_actor_role text,
                p_action text,
                p_case_id uuid,
                p_subject text,
                p_data jsonb,
                p_source_ip inet
            ) RETURNS void
            LANGUAGE sql
            SET search_path = pg_catalog, pg_temp
            AS $$
              INSERT INTO audit.events (actor_kind, actor_ref, actor_role, action, case_id, subject, data, source_ip)
              VALUES (p_actor_kind, p_actor_ref, p_actor_role, p_action, p_case_id, p_subject, coalesce(p_data, '{}'), p_source_ip)
            $$
            SQL,
            'GRANT EXECUTE ON FUNCTION audit.append(text, uuid, text, text, uuid, text, jsonb, inet) TO gms_audit',
            'GRANT INSERT (actor_kind, actor_ref, actor_role, action, case_id, subject, data, source_ip) ON audit.events TO gms_audit',

            // Rows that verify() returns: how many rows it checked, and the
            // first bad id with the problem (missing, broken_link, altered,
            // head_mismatch), or two NULLs when the range is sound.
            <<<'SQL'
            CREATE FUNCTION audit.verify(p_from bigint DEFAULT 1, p_to bigint DEFAULT NULL)
            RETURNS TABLE (checked bigint, first_bad_id bigint, problem text)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              e record;
              head record;
              expected_id bigint := greatest(coalesce(p_from, 1), 1);
              expected_prev bytea;
              n bigint := 0;
              range_end bigint;
            BEGIN
              SELECT h.last_id, h.last_hash INTO STRICT head FROM audit.chain_head h WHERE h.singleton;
              range_end := least(coalesce(p_to, head.last_id), head.last_id);

              IF expected_id = 1 THEN
                expected_prev := audit.genesis_hash();
              ELSE
                SELECT ev.hash INTO expected_prev FROM audit.events ev WHERE ev.id = expected_id - 1;
                IF NOT FOUND THEN
                  RETURN QUERY SELECT n, expected_id - 1, 'missing'::text;
                  RETURN;
                END IF;
              END IF;

              FOR e IN
                SELECT * FROM audit.events ev
                WHERE ev.id >= expected_id AND (p_to IS NULL OR ev.id <= p_to)
                ORDER BY ev.id
              LOOP
                IF e.id <> expected_id THEN
                  RETURN QUERY SELECT n, expected_id, 'missing'::text;
                  RETURN;
                END IF;
                IF e.prev_hash IS DISTINCT FROM expected_prev THEN
                  RETURN QUERY SELECT n, e.id, 'broken_link'::text;
                  RETURN;
                END IF;
                IF e.hash IS DISTINCT FROM audit.digest(e.prev_hash, e.id, e.occurred_at, e.actor_kind,
                    e.actor_ref, e.actor_role, e.action, e.case_id, e.subject, e.data, e.source_ip) THEN
                  RETURN QUERY SELECT n, e.id, 'altered'::text;
                  RETURN;
                END IF;
                expected_prev := e.hash;
                expected_id := expected_id + 1;
                n := n + 1;
              END LOOP;

              -- Rows removed from the end of the range, or of the chain.
              IF expected_id - 1 < range_end THEN
                RETURN QUERY SELECT n, expected_id, 'missing'::text;
                RETURN;
              END IF;
              IF range_end = head.last_id AND expected_id - 1 = head.last_id
                 AND expected_prev IS DISTINCT FROM head.last_hash THEN
                RETURN QUERY SELECT n, head.last_id, 'head_mismatch'::text;
                RETURN;
              END IF;

              RETURN QUERY SELECT n, NULL::bigint, NULL::text;
            END
            $$
            SQL,
            'GRANT EXECUTE ON FUNCTION audit.verify(bigint, bigint) TO gms_staff, gms_worker',

            // Auditors and the DPO read events that concern no case
            // (domain-model.md §7). SECURITY DEFINER: staff cannot read
            // role assignments directly.
            <<<'SQL'
            CREATE FUNCTION audit.staff_reviews_audit() RETURNS boolean
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT EXISTS (
                SELECT 1 FROM access.role_assignments r
                WHERE r.staff_user_id = NULLIF(current_setting('app.staff_id', true), '')::uuid
                  AND r.role IN ('auditor', 'dpo')
                  AND now() <@ tstzrange(r.valid_from, r.valid_to))
            $$
            SQL,
            'GRANT EXECUTE ON FUNCTION audit.staff_reviews_audit() TO gms_staff',

            'ALTER TABLE audit.events ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE audit.events FORCE ROW LEVEL SECURITY',
            'CREATE POLICY audit_append ON audit.events FOR INSERT TO gms_audit WITH CHECK (true)',
            // A case's events: the subquery reads cases.cases as the caller,
            // so the case's own policy (scope, senior-official queue and
            // exclusion set) decides. Nobody is above the exclusion set.
            <<<'SQL'
            CREATE POLICY staff_read ON audit.events FOR SELECT TO gms_staff USING (
              CASE
                WHEN case_id IS NOT NULL THEN
                  EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = events.case_id)
                ELSE
                  audit.staff_reviews_audit()
                  OR (actor_kind = 'staff'
                      AND actor_ref = NULLIF(current_setting('app.staff_id', true), '')::uuid)
              END)
            SQL,
            'GRANT SELECT ON audit.events TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP TABLE audit.events',
            'DROP TABLE audit.chain_head',
            'DROP FUNCTION audit.append(text, uuid, text, text, uuid, text, jsonb, inet)',
            'DROP FUNCTION audit.verify(bigint, bigint)',
            'DROP FUNCTION audit.staff_reviews_audit()',
            'DROP FUNCTION audit.chain()',
            'DROP FUNCTION audit.refuse_change()',
            'DROP FUNCTION audit.digest(bytea, bigint, timestamptz, text, uuid, text, text, uuid, text, jsonb, inet)',
            'DROP FUNCTION audit.genesis_hash()',
            'REVOKE USAGE ON SCHEMA audit FROM gms_worker',
        ]);
    }
};
