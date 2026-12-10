<?php

use App\Database\OwnerMigration;

/*
| The receipt credential and the citizen proof (ADR-0017; threat-model.md
| §6.1 DEV-1 and §7.5; data-model.md §3.2 and §5.3; issue #64).
|
| - identity.receipts holds no receipt text: only the HMAC of the
|   normalised receipt under the key manager's receipt-pepper (with its key
|   version), and the PIN's Argon2id hash. The site verifies the PIN and
|   reports the result to citizen.receipt_attempt, which keeps the lockout.
| - A successful attempt returns one proof per case of the receipt:
|   HMAC(secret, receipt ‖ case ‖ expiry), valid 15 minutes. The secret is
|   in identity.proof_secrets, which only gms_owner reads, so the citizen
|   site cannot mint a proof (TM-2.2). Two secrets are active at a time.
| - citizen.case_view shows one case to the holder of its proof: the public
|   stage only, never the internal state (domain-model.md §1.5).
| - gms_citizen calls the citizen.* functions and nothing else.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE identity.receipts (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                lookup_hash text NOT NULL UNIQUE CHECK (lookup_hash ~ '^[a-z0-9-]+:v[0-9]+:[A-Za-z0-9+/=]{43,88}$'),
                pin_hash text NOT NULL CHECK (pin_hash LIKE '$argon2id$%'),
                failed_attempts smallint NOT NULL DEFAULT 0 CHECK (failed_attempts BETWEEN 0 AND 4),
                lock_level smallint NOT NULL DEFAULT 0 CHECK (lock_level >= 0),
                locked_until timestamptz,
                created_at timestamptz NOT NULL DEFAULT now()
            )
            SQL,
            "COMMENT ON TABLE identity.receipts IS 'No receipt text: lookup_hash is the key manager HMAC (receipt-pepper) of the normalised receipt, with its key version (ADR-0017).'",

            <<<'SQL'
            CREATE TABLE identity.receipt_cases (
                receipt_id uuid NOT NULL REFERENCES identity.receipts (id),
                case_id uuid NOT NULL REFERENCES cases.cases (id),
                PRIMARY KEY (receipt_id, case_id)
            )
            SQL,
            'CREATE INDEX receipt_cases_case_id_idx ON identity.receipt_cases (case_id)',

            <<<'SQL'
            CREATE TABLE identity.proof_secrets (
                id smallint PRIMARY KEY GENERATED ALWAYS AS IDENTITY,
                secret bytea NOT NULL CHECK (length(secret) >= 32),
                created_at timestamptz NOT NULL DEFAULT now()
            )
            SQL,

            // No policies: only gms_owner and its functions read these.
            'ALTER TABLE identity.receipts ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE identity.receipts FORCE ROW LEVEL SECURITY',
            'ALTER TABLE identity.receipt_cases ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE identity.receipt_cases FORCE ROW LEVEL SECURITY',
            'ALTER TABLE identity.proof_secrets ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE identity.proof_secrets FORCE ROW LEVEL SECURITY',

            // 32 random bytes from two v4 UUIDs (pg_strong_random, 244
            // random bits), so no extension is needed.
            <<<'SQL'
            CREATE FUNCTION identity.random_secret() RETURNS bytea
            LANGUAGE sql VOLATILE
            SET search_path = pg_catalog, pg_temp
            AS $$ SELECT decode(replace(gen_random_uuid()::text || gen_random_uuid()::text, '-', ''), 'hex') $$
            SQL,

            // HMAC-SHA256 (RFC 2104) with the built-in sha256().
            <<<'SQL'
            CREATE FUNCTION identity.hmac_sha256(p_key bytea, p_message bytea) RETURNS bytea
            LANGUAGE plpgsql IMMUTABLE STRICT
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              k bytea := p_key;
              ipad bytea;
              opad bytea;
            BEGIN
              IF length(k) > 64 THEN
                k := sha256(k);
              END IF;
              k := k || decode(repeat('00', 64 - length(k)), 'hex');
              ipad := k;
              opad := k;
              FOR i IN 0..63 LOOP
                ipad := set_byte(ipad, i, get_byte(k, i) # 54);
                opad := set_byte(opad, i, get_byte(k, i) # 92);
              END LOOP;
              RETURN sha256(opad || sha256(ipad || p_message));
            END
            $$
            SQL,

            'INSERT INTO identity.proof_secrets (secret) VALUES (identity.random_secret())',

            // Monthly (threat-model.md §7.4). Keeps the two newest secrets,
            // so proofs made under the previous one live out their 15 minutes.
            <<<'SQL'
            CREATE FUNCTION identity.rotate_proof_secret() RETURNS void
            LANGUAGE sql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              INSERT INTO identity.proof_secrets (secret) VALUES (identity.random_secret());
              DELETE FROM identity.proof_secrets
              WHERE id NOT IN (SELECT id FROM identity.proof_secrets ORDER BY id DESC LIMIT 2);
            $$
            SQL,
            'GRANT EXECUTE ON FUNCTION identity.rotate_proof_secret() TO gms_worker',

            <<<'SQL'
            CREATE FUNCTION identity.make_proof(p_receipt_id uuid, p_case_id uuid, p_expires_at timestamptz) RETURNS text
            LANGUAGE sql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT format('r.%s.%s.%s.%s.%s', s.id, p_receipt_id, p_case_id, extract(epoch FROM p_expires_at)::bigint,
                encode(identity.hmac_sha256(s.secret, convert_to(
                  format('r|%s|%s|%s', p_receipt_id, p_case_id, extract(epoch FROM p_expires_at)::bigint), 'UTF8')), 'hex'))
              FROM identity.proof_secrets s
              ORDER BY s.id DESC
              LIMIT 1
            $$
            SQL,

            // The receipt a proof was made for, if the proof is genuine,
            // unexpired, for this case, and the receipt still opens the case.
            <<<'SQL'
            CREATE FUNCTION identity.check_proof(p_proof text, p_case_id uuid) RETURNS uuid
            LANGUAGE plpgsql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              parts text[];
              secret bytea;
              receipt uuid;
              expires bigint;
              expected text;
            BEGIN
              IF p_proof IS NULL OR p_proof !~ '^r\.[0-9]{1,5}\.[0-9a-f-]{36}\.[0-9a-f-]{36}\.[0-9]{1,12}\.[0-9a-f]{64}$' THEN
                RETURN NULL;
              END IF;
              parts := string_to_array(p_proof, '.');
              receipt := parts[3]::uuid;
              expires := parts[5]::bigint;

              IF parts[4]::uuid IS DISTINCT FROM p_case_id OR expires < extract(epoch FROM clock_timestamp()) THEN
                RETURN NULL;
              END IF;

              SELECT s.secret INTO secret FROM identity.proof_secrets s WHERE s.id = parts[2]::smallint;
              IF secret IS NULL THEN
                RETURN NULL;
              END IF;

              expected := encode(identity.hmac_sha256(secret, convert_to(
                format('r|%s|%s|%s', receipt, p_case_id, expires), 'UTF8')), 'hex');
              IF expected <> parts[6] THEN
                RETURN NULL;
              END IF;

              IF NOT EXISTS (SELECT 1 FROM identity.receipt_cases rc WHERE rc.receipt_id = receipt AND rc.case_id = p_case_id) THEN
                RETURN NULL;
              END IF;

              RETURN receipt;
            END
            $$
            SQL,

            // domain-model.md §1.5, the same mapping as App\Domain\Cases\PublicStage.
            <<<'SQL'
            CREATE FUNCTION cases.public_stage(p_state text) RETURNS text
            LANGUAGE sql IMMUTABLE STRICT
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT CASE p_state
                WHEN 'registered' THEN 'received'
                WHEN 'triage' THEN 'initial_review'
                WHEN 'resolved' THEN 'decision_made'
                WHEN 'appeal' THEN 'appeal'
                WHEN 'closed' THEN 'closed'
                ELSE 'being_looked_into'
              END
            $$
            SQL,

            // The PIN hash and lock state of one receipt. The site checks
            // the PIN itself (Argon2id), then calls citizen.receipt_attempt.
            <<<'SQL'
            CREATE FUNCTION citizen.receipt_lookup(p_lookup_hash text)
            RETURNS TABLE (receipt_id uuid, pin_hash text, locked_until timestamptz)
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT r.id, r.pin_hash, CASE WHEN r.locked_until > clock_timestamp() THEN r.locked_until END
              FROM identity.receipts r
              WHERE r.lookup_hash = p_lookup_hash
            $$
            SQL,

            // ADR-0017 control 4: 5 failures lock for 15 minutes, then each
            // further lock doubles, up to 24 hours. A success resets both.
            // While locked, even the right PIN is refused.
            <<<'SQL'
            CREATE FUNCTION citizen.receipt_attempt(p_receipt_id uuid, p_ok boolean)
            RETURNS TABLE (case_id uuid, proof text, expires_at timestamptz, locked_until timestamptz)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              r identity.receipts;
              moment timestamptz := clock_timestamp();
              expiry timestamptz := date_trunc('second', clock_timestamp()) + interval '15 minutes';
            BEGIN
              SELECT * INTO r FROM identity.receipts WHERE id = p_receipt_id FOR UPDATE;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no such receipt' USING ERRCODE = 'no_data_found';
              END IF;

              IF r.locked_until > moment THEN
                RETURN QUERY SELECT NULL::uuid, NULL::text, NULL::timestamptz, r.locked_until;
                RETURN;
              END IF;

              IF p_ok THEN
                UPDATE identity.receipts SET failed_attempts = 0, lock_level = 0, locked_until = NULL WHERE id = r.id;
                RETURN QUERY
                  SELECT rc.case_id, identity.make_proof(r.id, rc.case_id, expiry), expiry, NULL::timestamptz
                  FROM identity.receipt_cases rc WHERE rc.receipt_id = r.id
                  ORDER BY rc.case_id;
                RETURN;
              END IF;

              IF r.failed_attempts + 1 >= 5 THEN
                UPDATE identity.receipts
                SET failed_attempts = 0,
                    lock_level = r.lock_level + 1,
                    locked_until = moment + least(interval '15 minutes' * power(2, r.lock_level), interval '24 hours')
                WHERE id = r.id
                RETURNING identity.receipts.locked_until INTO r.locked_until;
              ELSE
                UPDATE identity.receipts SET failed_attempts = r.failed_attempts + 1, locked_until = NULL WHERE id = r.id;
                r.locked_until := NULL;
              END IF;

              RETURN QUERY SELECT NULL::uuid, NULL::text, NULL::timestamptz, r.locked_until;
            END
            $$
            SQL,

            // One case, for the holder of its proof. Internal state names,
            // staff and notes never leave this function. A merged case shows
            // its primary case's stage (domain-model.md §1.4).
            <<<'SQL'
            CREATE FUNCTION citizen.case_view(p_case_id uuid, p_proof text)
            RETURNS TABLE (reference text, public_stage text, public_note text, closure_reason text, stage_since timestamptz)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases;
              shown cases.cases;
            BEGIN
              IF identity.check_proof(p_proof, p_case_id) IS NULL THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'no_data_found';
              END IF;

              SELECT * INTO c FROM cases.cases WHERE id = p_case_id;
              shown := c;
              IF c.closure_reason = 'merged' THEN
                SELECT * INTO shown FROM cases.cases WHERE id = c.primary_case_id;
              END IF;

              RETURN QUERY SELECT
                c.reference,
                cases.public_stage(shown.state),
                CASE shown.state
                  WHEN 'awaiting_citizen' THEN 'information_needed'
                  WHEN 'on_hold' THEN 'paused'
                END,
                shown.closure_reason,
                shown.state_changed_at;
            END
            $$
            SQL,

            'GRANT EXECUTE ON FUNCTION citizen.receipt_lookup(text) TO gms_citizen',
            'GRANT EXECUTE ON FUNCTION citizen.receipt_attempt(uuid, boolean) TO gms_citizen',
            'GRANT EXECUTE ON FUNCTION citizen.case_view(uuid, text) TO gms_citizen',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION citizen.case_view(uuid, text)',
            'DROP FUNCTION citizen.receipt_attempt(uuid, boolean)',
            'DROP FUNCTION citizen.receipt_lookup(text)',
            'DROP FUNCTION cases.public_stage(text)',
            'DROP FUNCTION identity.check_proof(text, uuid)',
            'DROP FUNCTION identity.make_proof(uuid, uuid, timestamptz)',
            'DROP FUNCTION identity.rotate_proof_secret()',
            'DROP FUNCTION identity.hmac_sha256(bytea, bytea)',
            'DROP FUNCTION identity.random_secret()',
            'DROP TABLE identity.proof_secrets',
            'DROP TABLE identity.receipt_cases',
            'DROP TABLE identity.receipts',
        ]);
    }
};
