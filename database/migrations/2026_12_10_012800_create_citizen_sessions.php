<?php

use App\Database\OwnerMigration;

/*
| Citizen account sessions, part c of the citizen accounts (issue #374;
| threat model §5.3 pathway 4, TM-3.3; ASVS V7; Q147).
|
| - identity.citizen_sessions keeps only the SHA-256 of a session token. The
|   token is 256 random bits made by the citizen site and shown once; the
|   database never sees it.
| - A session ends after 7 days unused or 30 days in all, when the citizen
|   signs out or ends it from another session, or when a sixth one starts
|   (the least recently used goes).
| - citizen.sign_in_phone_otp is now the only way a code is checked from the
|   citizen site: a right code always starts a session, and says how many
|   wrong codes were tried on that number since the last sign-in (TM-3.3).
|   gms_citizen loses EXECUTE on citizen.verify_phone_otp.
| - citizen.account_session, end_account_session and list_account_sessions,
|   for gms_citizen, each take the token's hash.
| - identity.tidy_citizen_sessions(), for gms_worker, deletes sessions 30
|   days after they end.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE identity.citizen_sessions (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                account_id uuid NOT NULL REFERENCES identity.citizen_accounts (id),
                token_hash text NOT NULL UNIQUE CHECK (token_hash ~ '^[0-9a-f]{64}$'),
                created_at timestamptz NOT NULL,
                last_used_at timestamptz NOT NULL,
                expires_at timestamptz NOT NULL,
                ended_at timestamptz,
                ended_why text CHECK (ended_why IN ('signed_out', 'ended', 'limit')),
                CONSTRAINT citizen_sessions_end CHECK ((ended_at IS NULL) = (ended_why IS NULL)),
                CONSTRAINT citizen_sessions_times CHECK (
                    last_used_at >= created_at AND expires_at > created_at AND expires_at <= created_at + interval '30 days')
            )
            SQL,
            "COMMENT ON TABLE identity.citizen_sessions IS 'Signed-in citizen accounts (threat model §5.3; Q147): only the SHA-256 of each token. 7 days idle, 30 days in all, 5 live per account; deleted 30 days after the end.'",
            'CREATE INDEX citizen_sessions_account_idx ON identity.citizen_sessions (account_id, last_used_at)',
            'ALTER TABLE identity.citizen_sessions ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE identity.citizen_sessions FORCE ROW LEVEL SECURITY',

            // What a session was made with never changes; an ended one never changes again.
            <<<'SQL'
            CREATE FUNCTION identity.guard_citizen_session() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF TG_OP = 'DELETE' THEN
                IF least(coalesce(OLD.ended_at, 'infinity'), OLD.expires_at, OLD.last_used_at + interval '7 days')
                     >= clock_timestamp() - interval '30 days' THEN
                  RAISE EXCEPTION 'a session is kept 30 days after it ends' USING ERRCODE = '55000';
                END IF;
                RETURN OLD;
              END IF;
              IF (NEW.id, NEW.account_id, NEW.token_hash, NEW.created_at, NEW.expires_at)
                   IS DISTINCT FROM (OLD.id, OLD.account_id, OLD.token_hash, OLD.created_at, OLD.expires_at) THEN
                RAISE EXCEPTION 'a session keeps its account, token and times' USING ERRCODE = '55000';
              END IF;
              IF OLD.ended_at IS NOT NULL AND NEW IS DISTINCT FROM OLD THEN
                RAISE EXCEPTION 'an ended session stays ended' USING ERRCODE = '55000';
              END IF;
              IF NEW.last_used_at < OLD.last_used_at THEN
                RAISE EXCEPTION 'a session''s last use only moves on' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION identity.guard_citizen_session() FROM PUBLIC',
            'CREATE TRIGGER guard_citizen_session BEFORE UPDATE OR DELETE ON identity.citizen_sessions FOR EACH ROW EXECUTE FUNCTION identity.guard_citizen_session()',

            // The live session with this token hash, or a row of nulls.
            <<<'SQL'
            CREATE FUNCTION identity.live_citizen_session(p_session_hash text) RETURNS identity.citizen_sessions
            LANGUAGE sql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT s.* FROM identity.citizen_sessions s
              WHERE s.token_hash = p_session_hash AND s.ended_at IS NULL
                AND s.expires_at > clock_timestamp() AND s.last_used_at > clock_timestamp() - interval '7 days'
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION identity.live_citizen_session(text) FROM PUBLIC',

            // Starts a session for an account whose code was just right; ends the least recently used beyond 4 others.
            <<<'SQL'
            CREATE FUNCTION identity.start_citizen_session(p_account_id uuid, p_session_hash text)
            RETURNS TABLE (session_id uuid, expires_at timestamptz)
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            #variable_conflict use_column
            DECLARE
              t timestamptz := clock_timestamp();
              s identity.citizen_sessions;
              gone uuid;
            BEGIN
              PERFORM 1 FROM identity.citizen_accounts a WHERE a.id = p_account_id FOR UPDATE;
              FOR gone IN
                UPDATE identity.citizen_sessions SET ended_at = t, ended_why = 'limit'
                WHERE id IN (
                  SELECT l.id FROM identity.citizen_sessions l
                  WHERE l.account_id = p_account_id AND l.ended_at IS NULL AND l.expires_at > t
                    AND l.last_used_at > t - interval '7 days'
                  ORDER BY l.last_used_at DESC, l.id DESC
                  OFFSET 4)
                RETURNING id
              LOOP
                PERFORM audit.append('citizen', NULL, NULL, 'citizen_session.ended', NULL,
                  'identity.citizen_sessions:' || gone::text, jsonb_build_object('why', 'limit'), NULL);
              END LOOP;

              INSERT INTO identity.citizen_sessions (account_id, token_hash, created_at, last_used_at, expires_at)
              VALUES (p_account_id, p_session_hash, t, t, t + interval '30 days')
              RETURNING * INTO s;
              PERFORM audit.append('citizen', NULL, NULL, 'citizen_session.started', NULL,
                'identity.citizen_sessions:' || s.id::text, jsonb_build_object('account', p_account_id), NULL);

              RETURN QUERY SELECT s.id, s.expires_at;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION identity.start_citizen_session(uuid, text) FROM PUBLIC',

            // A right code starts a session; a wrong one returns no row and counts.
            <<<'SQL'
            CREATE FUNCTION citizen.sign_in_phone_otp(p_challenge_id uuid, p_code_hash text, p_session_hash text)
            RETURNS TABLE (account_id uuid, session_id uuid, expires_at timestamptz, failed_tries integer)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            #variable_conflict use_column
            DECLARE
              lookup text;
              before timestamptz;
              account uuid;
              tries integer;
              started record;
            BEGIN
              IF p_session_hash IS NULL OR p_session_hash !~ '^[0-9a-f]{64}$' THEN
                RAISE EXCEPTION 'a session is the SHA-256 of its token' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              SELECT q.phone_lookup INTO lookup FROM identity.otp_challenges q WHERE q.id = p_challenge_id;
              SELECT a.last_sign_in_at INTO before FROM identity.citizen_accounts a WHERE a.phone_lookup = lookup;

              account := citizen.verify_phone_otp(p_challenge_id, p_code_hash);
              IF account IS NULL THEN
                RETURN;
              END IF;

              SELECT coalesce(sum(q.wrong_tries), 0)::integer INTO tries
              FROM identity.otp_challenges q
              WHERE q.phone_lookup = lookup AND (before IS NULL OR q.requested_at > before);

              SELECT * INTO started FROM identity.start_citizen_session(account, p_session_hash);
              RETURN QUERY SELECT account, started.session_id, started.expires_at, tries;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.sign_in_phone_otp(uuid, text, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.sign_in_phone_otp(uuid, text, text) TO gms_citizen',
            'REVOKE EXECUTE ON FUNCTION citizen.verify_phone_otp(uuid, text) FROM gms_citizen',

            // The signed-in account, or no row. Notes the use at most once a minute.
            <<<'SQL'
            CREATE FUNCTION citizen.account_session(p_session_hash text)
            RETURNS TABLE (account_id uuid, session_id uuid, expires_at timestamptz)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            #variable_conflict use_column
            DECLARE
              s identity.citizen_sessions;
            BEGIN
              s := identity.live_citizen_session(p_session_hash);
              IF s.id IS NULL THEN
                RETURN;
              END IF;
              IF s.last_used_at < clock_timestamp() - interval '1 minute' THEN
                UPDATE identity.citizen_sessions SET last_used_at = clock_timestamp() WHERE id = s.id;
              END IF;
              RETURN QUERY SELECT s.account_id, s.id, s.expires_at;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.account_session(text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.account_session(text) TO gms_citizen',

            // Signs out (no id, or this session's id), or ends another session of the same account.
            <<<'SQL'
            CREATE FUNCTION citizen.end_account_session(p_session_hash text, p_session_id uuid) RETURNS boolean
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              s identity.citizen_sessions;
              gone uuid;
              why text;
            BEGIN
              s := identity.live_citizen_session(p_session_hash);
              IF s.id IS NULL THEN
                RETURN false;
              END IF;

              UPDATE identity.citizen_sessions e
              SET ended_at = clock_timestamp(), ended_why = CASE WHEN e.id = s.id THEN 'signed_out' ELSE 'ended' END
              WHERE e.id = coalesce(p_session_id, s.id) AND e.account_id = s.account_id AND e.ended_at IS NULL
              RETURNING e.id, e.ended_why INTO gone, why;
              IF gone IS NULL THEN
                RETURN false;
              END IF;

              PERFORM audit.append('citizen', NULL, NULL, 'citizen_session.ended', NULL,
                'identity.citizen_sessions:' || gone::text, jsonb_build_object('why', why), NULL);
              RETURN true;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.end_account_session(text, uuid) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.end_account_session(text, uuid) TO gms_citizen',

            // The account's live sessions, most recently used first (ASVS V7.5: see and end your sessions).
            <<<'SQL'
            CREATE FUNCTION citizen.list_account_sessions(p_session_hash text)
            RETURNS TABLE (session_id uuid, created_at timestamptz, last_used_at timestamptz, expires_at timestamptz, current boolean)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            #variable_conflict use_column
            DECLARE
              s identity.citizen_sessions;
            BEGIN
              s := identity.live_citizen_session(p_session_hash);
              IF s.id IS NULL THEN
                RETURN;
              END IF;
              RETURN QUERY
                SELECT l.id, l.created_at, l.last_used_at, l.expires_at, l.id = s.id
                FROM identity.citizen_sessions l
                WHERE l.account_id = s.account_id AND l.ended_at IS NULL AND l.expires_at > clock_timestamp()
                  AND l.last_used_at > clock_timestamp() - interval '7 days'
                ORDER BY l.last_used_at DESC, l.id DESC;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.list_account_sessions(text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.list_account_sessions(text) TO gms_citizen',

            <<<'SQL'
            CREATE FUNCTION identity.tidy_citizen_sessions() RETURNS integer
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              gone integer;
            BEGIN
              DELETE FROM identity.citizen_sessions s
              WHERE least(coalesce(s.ended_at, 'infinity'), s.expires_at, s.last_used_at + interval '7 days')
                    < clock_timestamp() - interval '30 days';
              GET DIAGNOSTICS gone = ROW_COUNT;
              RETURN gone;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION identity.tidy_citizen_sessions() FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION identity.tidy_citizen_sessions() TO gms_worker',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION identity.tidy_citizen_sessions()',
            'DROP FUNCTION citizen.list_account_sessions(text)',
            'DROP FUNCTION citizen.end_account_session(text, uuid)',
            'DROP FUNCTION citizen.account_session(text)',
            'GRANT EXECUTE ON FUNCTION citizen.verify_phone_otp(uuid, text) TO gms_citizen',
            'DROP FUNCTION citizen.sign_in_phone_otp(uuid, text, text)',
            'DROP FUNCTION identity.start_citizen_session(uuid, text)',
            'DROP FUNCTION identity.live_citizen_session(text)',
            'DROP TABLE identity.citizen_sessions',
            'DROP FUNCTION identity.guard_citizen_session()',
        ]);
    }
};
